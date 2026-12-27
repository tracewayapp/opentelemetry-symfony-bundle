<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\XRay;

use OpenTelemetry\API\Baggage\Propagation\BaggagePropagator;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\Propagation\MultiTextMapPropagator;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SpanProcessorInterface;
use Traceway\OpenTelemetryBundle\Sdk\SdkBootstrapper;

/** Wires the X-Ray ID generator and propagator into the OpenTelemetry globals; built at boot, before anything reads them. */
final class XRayBootstrapper
{
    /**
     * @param iterable<SpanProcessorInterface> $spanProcessors
     */
    public function __construct(string $propagator, string $idGenerator, iterable $spanProcessors = [], ?SamplerInterface $sampler = null)
    {
        if (!class_exists(\OpenTelemetry\Contrib\Aws\Xray\Propagator::class)) {
            throw new \LogicException('X-Ray support requires "open-telemetry/contrib-aws". Run "composer require open-telemetry/contrib-aws".');
        }

        Globals::registerInitializer(
            static function (Configurator $configurator) use ($propagator, $idGenerator, $spanProcessors, $sampler): Configurator {
                if ('xray' === $idGenerator && !Sdk::isDisabled()) {
                    $configurator = $configurator->withTracerProvider(
                        SdkBootstrapper::createTracerProvider($spanProcessors, $sampler, new \OpenTelemetry\Contrib\Aws\Xray\IdGenerator())
                    );
                }

                if ('w3c' !== $propagator) {
                    $xray = new \OpenTelemetry\Contrib\Aws\Xray\Propagator();
                    $p = 'xray' === $propagator
                        ? $xray
                        : new MultiTextMapPropagator([TraceContextPropagator::getInstance(), BaggagePropagator::getInstance(), $xray]);
                    $configurator = $configurator->withPropagator($p);
                }

                return $configurator;
            }
        );
    }
}
