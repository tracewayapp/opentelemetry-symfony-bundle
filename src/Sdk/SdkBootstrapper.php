<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Sdk;

use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Common\Util\ShutdownHandler;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\SdkAutoloader;
use OpenTelemetry\SDK\Trace\ExporterFactory;
use OpenTelemetry\SDK\Trace\IdGeneratorInterface;
use OpenTelemetry\SDK\Trace\SamplerFactory;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorFactory;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;

/**
 * Rebuilds the tracer provider the SDK makes from its environment variables, with the application's own services in it.
 */
final class SdkBootstrapper
{
    use LogsMessagesTrait;

    /**
     * @param iterable<SpanProcessorInterface> $spanProcessors run in this order, before the exporting one
     */
    public function __construct(iterable $spanProcessors = [], ?SamplerInterface $sampler = null)
    {
        Globals::registerInitializer(static fn (Configurator $configurator): Configurator => Sdk::isDisabled() || !SdkAutoloader::isEnabled()
            ? $configurator
            : $configurator->withTracerProvider(self::createTracerProvider($spanProcessors, $sampler)));
    }

    /**
     * @param iterable<SpanProcessorInterface> $spanProcessors
     */
    public static function createTracerProvider(iterable $spanProcessors = [], ?SamplerInterface $sampler = null, ?IdGeneratorInterface $idGenerator = null): TracerProvider
    {
        $exporter = null;
        try {
            $exporter = (new ExporterFactory())->create();
        } catch (\Throwable $e) {
            self::logWarning('Unable to create span exporter from OTEL_TRACES_EXPORTER', ['exception' => $e]);
        }

        try {
            $sampler ??= (new SamplerFactory())->create();
        } catch (\Throwable $e) {
            self::logWarning('Unable to create sampler from OTEL_TRACES_SAMPLER', ['exception' => $e]);
        }

        $provider = new TracerProvider(
            array_values([...$spanProcessors, (new SpanProcessorFactory())->create($exporter)]),
            $sampler,
            null,
            null,
            $idGenerator,
        );

        // Without this, BatchSpanProcessor never flushes in short-lived FPM processes.
        ShutdownHandler::register($provider->shutdown(...));

        return $provider;
    }
}
