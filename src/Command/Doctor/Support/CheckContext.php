<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Support;

use OpenTelemetry\SDK\Common\Configuration\Defaults;
use OpenTelemetry\SDK\Common\Configuration\KnownValues;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

final class CheckContext
{
    public function __construct(
        public readonly ParameterBagInterface $params,
        public readonly EnvReaderInterface $env,
        public readonly GlobalsAccessorInterface $globals,
        public readonly bool $skipNetwork,
        public readonly float $networkTimeoutSeconds = 1.0,
    ) {
    }

    public function param(string $key, mixed $default = null): mixed
    {
        if (!$this->params->has($key)) {
            return $default;
        }

        return $this->params->get($key);
    }

    public function traceProtocol(): ?string
    {
        $value = $this->env->get('OTEL_EXPORTER_OTLP_TRACES_PROTOCOL')
            ?? $this->env->get('OTEL_EXPORTER_OTLP_PROTOCOL');

        return null === $value ? null : strtolower($value);
    }

    /** @return array<string, string> Effective OTLP transport protocol by signal. */
    public function otlpProtocols(): array
    {
        $default = $this->protocol('OTEL_EXPORTER_OTLP_PROTOCOL', Defaults::OTEL_EXPORTER_OTLP_PROTOCOL);
        $protocols = [];
        // The SDK configures all three providers independently of the bundle's instrumentations.
        foreach (['TRACES', 'METRICS', 'LOGS'] as $signal) {
            $exporter = $this->env->get('OTEL_'.$signal.'_EXPORTER') ?? 'otlp';
            if ('otlp' === strtolower(trim($exporter))) {
                $protocols[strtolower($signal)] = $this->protocol('OTEL_EXPORTER_OTLP_'.$signal.'_PROTOCOL', $default);
            }
        }

        return $protocols;
    }

    private function protocol(string $key, string $fallback): string
    {
        $protocol = strtolower($this->env->get($key) ?? '');

        return \in_array($protocol, KnownValues::VALUES_OTLP_PROTOCOL, true) ? $protocol : $fallback;
    }
}
