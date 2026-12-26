<?php

declare(strict_types=1);

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextStamp;

require __DIR__.'/checkout.php';

$trace = '1234567890abcdef1234567890abcdef';
$parent = '0123456789abcdef';
if ('produce' === $argv[2]) {
    $stamp = new TraceContextStamp(['traceparent' => "00-$trace-$parent-01"]);
    echo serialize(new Envelope(new stdClass(), [$stamp]));
    exit;
}

$envelope = unserialize(stream_get_contents(STDIN), ['allowed_classes' => [Envelope::class, TraceContextStamp::class, stdClass::class]]);
if (!$envelope instanceof Envelope || !$envelope->last(TraceContextStamp::class) || null !== $envelope->last(TraceContextStamp::class)->getSentAt()) {
    throw new RuntimeException('A legacy message must be readable without a queue timestamp.');
}
$exporter = new InMemoryExporter();
$provider = new TracerProvider(new SimpleSpanProcessor($exporter));
Globals::registerInitializer(static fn (Configurator $config) => $config
    ->withTracerProvider($provider)
    ->withPropagator(TraceContextPropagator::getInstance()));
(new MessageBus([new OpenTelemetryMiddleware()]))->dispatch($envelope->with(new ReceivedStamp('async')));
$spans = $exporter->getSpans();
if (1 !== count($spans) || $spans[0]->getTraceId() !== $trace || $spans[0]->getParentSpanId() !== $parent) {
    throw new RuntimeException('A legacy message lost its trace context.');
}
echo "Legacy Messenger envelope consumed with its original trace and parent.\n";
