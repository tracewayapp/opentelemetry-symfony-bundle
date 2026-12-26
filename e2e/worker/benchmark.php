<?php

declare(strict_types=1);

use OpenTelemetry\Contrib\Otlp\ContentTypes;
use OpenTelemetry\Contrib\Otlp\SpanExporter;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;

require dirname(__DIR__).'/vendor/autoload.php';

// Keep the SDK conversion and serialization work, exclude network and Collector latency.
final class MeasuringTransport implements TransportInterface
{
    public int $bytes = 0;

    public function __construct(private readonly string $type)
    {
    }

    public function contentType(): string
    {
        return $this->type;
    }

    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        $this->bytes = strlen($payload);

        return new CompletedFuture(null);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return true;
    }
}

$memory = new InMemoryExporter();
$provider = new TracerProvider(new SimpleSpanProcessor($memory));
$tracer = $provider->getTracer('traceway-benchmark');
for ($i = 0; $i < 20; ++$i) {
    $tracer->spanBuilder('GET /items/{id}')->setSpanKind(\OpenTelemetry\API\Trace\SpanKind::KIND_SERVER)
        ->setAttributes(['http.request.method' => 'GET', 'http.route' => '/items/{id}', 'http.response.status_code' => 200])
        ->startSpan()->end();
}
$batch = $memory->getSpans();
foreach ([ContentTypes::JSON, ContentTypes::PROTOBUF] as $format) {
    $transport = new MeasuringTransport($format);
    $exporter = new SpanExporter($transport);
    $times = [];
    for ($i = -5; $i < 100; ++$i) {
        $start = hrtime(true);
        if (!$exporter->export($batch)->await() || 0 === $transport->bytes || 20 !== count($batch)) {
            throw new RuntimeException('Export failed');
        }
        if ($i >= 0) {
            $times[] = (hrtime(true) - $start) / 1e6;
        }
    }
    sort($times);
    printf("%s, %s, 20 spans, %d bytes, p50 %.3f ms, p95 %.3f ms\n",
        $format, extension_loaded('protobuf') ? 'ext-protobuf' : 'pure PHP', $transport->bytes, $times[49], $times[94]);
    if ($times[94] > 250) {
        throw new RuntimeException('Serialization exceeded 250 ms per batch');
    }
}
