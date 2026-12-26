<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle;

use OpenTelemetry\API\Trace\SpanKind;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/**
 * Lightweight helper for creating OpenTelemetry spans with minimal boilerplate.
 *
 * Inject this service wherever you need manual instrumentation:
 *
 *     $this->tracing->trace('cache.get', function () use ($key) {
 *         return $this->redis->get($key);
 *     }, attributes: ['cache.key' => $key]);
 */
final class Tracing implements TracingInterface, ResetInterface
{
    use TracerAwareTrait;

    public function __construct(
        private readonly string $tracerName = 'opentelemetry-symfony',
    ) {
    }

    /**
     * @param non-empty-string $name
     * @param SpanKind::KIND_* $kind
     */
    public function trace(
        string $name,
        callable $callback,
        array $attributes = [],
        int $kind = SpanKind::KIND_INTERNAL,
    ): mixed {
        if (FiberContext::isUnbound() || !$this->isEnabled()) {
            return $callback();
        }

        $span = $this->getTracer()
            ->spanBuilder(Utf8::scrub($name))
            ->setSpanKind($kind)
            ->setAttributes([] === $attributes ? [] : Utf8::attributes($attributes))
            ->startSpan();

        $open = OpenSpan::activate($this, $span);

        try {
            // Status stays UNSET on success, per the OTel spec for instrumentation.
            return $callback();
        } catch (\Throwable $e) {
            SpanFailure::record($span, $e);

            throw $e;
        } finally {
            $open->end();
        }
    }

    public function reset(): void
    {
        $this->resetTracer();
    }
}
