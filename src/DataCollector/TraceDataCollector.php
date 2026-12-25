<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DataCollector;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\DataCollector\DataCollector;
use Traceway\OpenTelemetryBundle\Util\ClassName;
use Traceway\OpenTelemetryBundle\Util\CurrentTrace;

/**
 * Shows the trace of a request in the web profiler, with a link to it in the backend.
 */
final class TraceDataCollector extends DataCollector
{
    public function __construct(
        private readonly CurrentTrace $trace,
    ) {
    }

    public function collect(Request $request, Response $response, ?\Throwable $exception = null): void
    {
        $provider = Globals::tracerProvider();

        $this->data = [
            'trace_id' => $this->trace->id(),
            'url' => $this->trace->url(),
            'sampled' => Span::getCurrent()->getContext()->isSampled(),
            'provider' => ClassName::short($provider::class),
        ];
    }

    public function getName(): string
    {
        return 'open_telemetry';
    }

    public function getTraceId(): ?string
    {
        return $this->string('trace_id');
    }

    public function getUrl(): ?string
    {
        return $this->string('url');
    }

    public function isSampled(): bool
    {
        return \is_array($this->data) && true === ($this->data['sampled'] ?? null);
    }

    public function getProvider(): ?string
    {
        return $this->string('provider');
    }

    public static function getTemplate(): string
    {
        return '@OpenTelemetry/collector.html.twig';
    }

    private function string(string $key): ?string
    {
        $value = \is_array($this->data) ? $this->data[$key] ?? null : null;

        return \is_string($value) ? $value : null;
    }
}
