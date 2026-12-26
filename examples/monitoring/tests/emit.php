<?php

declare(strict_types=1);

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Contrib\Otlp\MetricConverter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use OpenTelemetry\SDK\Metrics\TemporalityPreference;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageRetriedEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetryMetricsSubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMetricsMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextStamp;
use Traceway\OpenTelemetryBundle\Messenger\WorkerMetrics;

require dirname(__DIR__, 3).'/vendor/autoload.php';

// Capture two OTLP exports without opening a socket or contacting a service.
$exporter = new InMemoryExporter(temporality: TemporalityPreference::delta());
$reader = new ExportingReader($exporter);
$provider = MeterProvider::builder()
    ->setResource(ResourceInfo::create(Attributes::create(['service.name' => 'shop', 'service.instance.id' => 'shop-1'])))
    ->addReader($reader)
    ->build();
Globals::registerInitializer(static fn (Configurator $config) => $config->withMeterProvider($provider));

$http = new OpenTelemetryMetricsSubscriber();
$kernel = new HttpKernel(new EventDispatcher(), new ControllerResolver());
$messenger = new WorkerMetrics();
$bus = new MessageBus([new OpenTelemetryMetricsMiddleware(worker: $messenger)]);
$worker = new Worker(['async' => new InMemoryTransport()], $bus);
$messenger->onStart(new WorkerStartedEvent($worker));
Health::configure('opentelemetry-symfony');

for ($i = 0; $i < 2; ++$i) {
    foreach ([200, 503] as $status) {
        $request = Request::create('/orders/123');
        $request->attributes->set('_route_params', ['id' => '123']);
        $request->attributes->set('_route', 'orders');
        $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $http->onRequest($event);
        $http->onRoute($event);
        $http->onTerminate(new TerminateEvent($kernel, $request, new Response('', $status)));
    }

    $message = $bus->dispatch(new stdClass(), [new ReceivedStamp('async'), new TraceContextStamp([], microtime(true) - 3)]);
    $messenger->onFailed(new WorkerMessageFailedEvent($message, 'async', new RuntimeException('failed')));
    $messenger->onRetried(new WorkerMessageRetriedEvent($message, 'async'));
    $messenger->deadLettered('async');
    Health::record('export.failure');
    $reader->collect();
    echo base64_encode((new MetricConverter())->convert($exporter->collect(true))->serializeToString()), "\n";
}
