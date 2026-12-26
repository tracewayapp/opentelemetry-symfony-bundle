<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Support;

use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Traceway\OpenTelemetryBundle\Tracing;

/** @internal Run the bundle's tracing helper without application processors, exporters or parent spans. */
final class LocalTracing
{
    /**
     * @template T
     *
     * @param callable(Tracing): T $operation
     *
     * @return T
     */
    public static function run(callable $operation, ?InMemoryExporter $exporter = null): mixed
    {
        $provider = new TracerProvider(
            null === $exporter ? [] : new SimpleSpanProcessor($exporter),
            resource: ResourceInfoFactory::emptyResource(),
        );
        $scope = Configurator::createNoop()
            ->withTracerProvider($provider)
            ->storeInContext(Context::getRoot())
            ->activate();

        try {
            return $operation(new Tracing('traceway.cli'));
        } finally {
            try {
                $provider->shutdown();
            } finally {
                $scope->detach();
            }
        }
    }
}
