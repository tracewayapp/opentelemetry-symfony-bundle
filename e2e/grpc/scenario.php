<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use OpenTelemetry\Contrib\Grpc\GrpcTransportFactory;
use OpenTelemetry\SDK\Registry;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Traceway\GrpcTest\App;

$refused = 'refused' === ($argv[1] ?? '');
$port = $refused ? 14317 : 4317;

// The PHP SDK reads the process environment during Composer autoload.
foreach ([
    'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
    'OTEL_PHP_LOG_DESTINATION' => 'stderr',
    'OTEL_SERVICE_NAME' => 'traceway-grpc-test',
    'OTEL_TRACES_EXPORTER' => 'otlp',
    'OTEL_METRICS_EXPORTER' => 'otlp',
    'OTEL_LOGS_EXPORTER' => 'otlp',
    'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc',
    'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://127.0.0.1:'.$port,
    'OTEL_EXPORTER_OTLP_TIMEOUT' => '1000',
    'OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE' => 'delta',
    'OTEL_METRICS_EXEMPLAR_FILTER' => 'trace_based',
] as $key => $value) {
    $_SERVER[$key] = $_ENV[$key] = $value;
    putenv($key.'='.$value);
}

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/App.php';

if (!extension_loaded('grpc') || !is_a(Registry::transportFactory('grpc'), GrpcTransportFactory::class, true)) {
    throw new RuntimeException('The native gRPC transport is missing.');
}
printf("PHP %s, ext-grpc %s, transport-grpc %s, Symfony %s\n", \PHP_VERSION, phpversion('grpc'), InstalledVersions::getPrettyVersion('open-telemetry/transport-grpc'), App::VERSION);

if (!$refused) {
    $deadline = microtime(true) + 10;
    while (!$socket = @stream_socket_client('tcp://127.0.0.1:4317', timeout: 0.2)) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Collector startup exceeded 10 seconds.');
        }
        usleep(100_000);
    }
    fclose($socket);
}

$kernel = new App('prod', false);
$doctor = new CommandTester((new Application($kernel))->find('traceway:doctor'));
$exit = $doctor->execute(['--format' => 'json', '--only' => 'grpc_transport,otlp_endpoint_reachable']);
$checks = json_decode($doctor->getDisplay(), true, 16, \JSON_THROW_ON_ERROR)['checks'];
$states = array_column($checks, 'status', 'name');
if (($refused ? 1 : 0) !== $exit || 'ok' !== $states['grpc_transport'] || ($refused ? 'error' : 'ok') !== $states['otlp_endpoint_reachable']) {
    throw new RuntimeException('Unexpected doctor report. '.$doctor->getDisplay());
}

foreach (['available' => [200, 'reserved', '1'], 'unavailable' => [503, 'Inventory unavailable', '2']] as $state => [$status, $body, $digit]) {
    $request = Request::create('http://localhost/checkout/'.$state);
    $request->headers->set('traceparent', '00-'.str_repeat($digit, 32).'-'.str_repeat($digit, 16).'-01');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    if ($status !== $response->getStatusCode() || $body !== $response->getContent()) {
        throw new RuntimeException('Unexpected checkout response for '.$state);
    }
}
$kernel->shutdown();

printf("Checkout returned HTTP 200 and 503 with the receiver %s.\n", $refused ? 'unavailable' : 'listening');
