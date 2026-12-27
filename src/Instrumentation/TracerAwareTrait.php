<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

/**
 * Lazy tracer resolution that never pins a noop tracer seen before SDK init.
 * Using classes must declare a `private readonly string $tracerName` property.
 */
trait TracerAwareTrait
{
    private ?TracerInterface $tracer = null;

    /** @var \WeakMap<TracerProvider, TracerInterface>|null One SDK scope, evicted when the provider goes away. */
    private ?\WeakMap $sdkTracer = null;

    private function isEnabled(): bool
    {
        return $this->getTracer()->isEnabled();
    }

    private function getTracer(): TracerInterface
    {
        if (null !== $this->tracer) {
            return $this->tracer;
        }

        $provider = Globals::tracerProvider();
        // The SDK updates live tracers when the configuration changes. On a
        // worker reset recheck the provider before reusing the instrumentation
        // scope. A replacement provider must never inherit the previous tracer.
        if (isset($this->sdkTracer[$provider])) {
            return $this->tracer = $this->sdkTracer[$provider];
        }

        $this->sdkTracer = null;
        $tracer = $provider->getTracer(
            $this->tracerName,
            OpenTelemetryBundle::version(),
            OpenTelemetryBundle::SCHEMA_URL,
        );

        // Only memoize a live tracer, so a noop seen before SDK init isn't pinned.
        if ($tracer->isEnabled()) {
            $this->tracer = $tracer;
            if ($provider instanceof TracerProvider) {
                $this->sdkTracer = new \WeakMap();
                $this->sdkTracer[$provider] = $tracer;
            }
        }

        return $tracer;
    }

    private function resetTracer(): void
    {
        $this->tracer = null;
    }
}
