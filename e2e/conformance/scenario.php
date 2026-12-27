<?php

declare(strict_types=1);

// Makes the bundle emit every kind of span, metric and log record it has, and sends them to the checker.

use OpenTelemetry\API\Globals;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Worker;
use Traceway\OpenTelemetryBundle\Conformance\ConformanceKernel;
use Traceway\OpenTelemetryBundle\Conformance\Order;

foreach ([
    'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
    'OTEL_SERVICE_NAME' => 'conformance',
    'OTEL_TRACES_EXPORTER' => 'otlp',
    'OTEL_METRICS_EXPORTER' => 'otlp',
    'OTEL_LOGS_EXPORTER' => 'otlp',
    'OTEL_EXPORTER_OTLP_ENDPOINT' => $argv[1] ?? 'http://127.0.0.1:28318',
    'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/protobuf',
] as $name => $value) {
    $_SERVER[$name] = $_ENV[$name] = $value;
    putenv("$name=$value");
}

require __DIR__.'/vendor/autoload.php';

$discard = ['file', '/dev/null', 'w'];
$upstream = proc_open([\PHP_BINARY, '-S', ConformanceKernel::UPSTREAM, '-t', __DIR__.'/public'], [1 => $discard, 2 => $discard], $pipes);
register_shutdown_function(static fn (): bool => proc_terminate($upstream));
for ($i = 0; $i < 50 && false === @file_get_contents('http://'.ConformanceKernel::UPSTREAM.'/ok'); ++$i) {
    usleep(100_000);
}

$kernel = new ConformanceKernel('prod', false);
$kernel->boot();
$container = $kernel->getContainer();

foreach (['/checkout/7?sig=secret' => 200, '/fail' => 500, '/stream' => 200, '/missing' => 404] as $path => $expected) {
    $request = Request::create($path, server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_TENANT' => 'acme', 'HTTP_USER_AGENT' => 'conformance']);
    // Symfony's browser notification channel writes to the request's flash bag.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->server->set('REQUEST_TIME_FLOAT', microtime(true));
    $response = $kernel->handle($request);
    ob_start();
    $response->sendContent();
    ob_end_clean();
    $kernel->terminate($request, $response);
    if ($expected !== $response->getStatusCode()) {
        throw new RuntimeException(sprintf('%s answered %d instead of %d.', $path, $response->getStatusCode(), $expected));
    }
}

// Dispatched here, since the kernel empties in-memory transports between requests.
$bus = $container->get('conformance.messenger.default_bus');
$bus->dispatch(new Order());
$bus->dispatch(new Order(isValid: false), [new RedeliveryStamp(1)]);
\Traceway\OpenTelemetryBundle\Instrumentation\Health::record('conformance.probe');
$dispatcher = $container->get('conformance.event_dispatcher');
$dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
(new Worker(['async' => $container->get('conformance.messenger.transport.async')], $bus, $dispatcher))->run(['sleep' => 0, 'time_limit' => 5]);

// The schedule is due every second; the listener above stops this worker after two runs.
(new Worker(['scheduler_default' => $container->get('conformance.messenger.transport.scheduler_default')], $bus, $dispatcher))->run(['sleep' => 100_000, 'time_limit' => 10]);

$application = new Application($kernel);
$application->setAutoExit(false);
$application->run(new ArrayInput(['command' => 'app:import']), new NullOutput());
$application->run(new ArrayInput(['command' => 'app:import', '--fail' => true]), new NullOutput());

foreach ([Globals::tracerProvider(), Globals::meterProvider(), Globals::loggerProvider()] as $provider) {
    $provider->forceFlush();
}
echo "Scenario done\n";
