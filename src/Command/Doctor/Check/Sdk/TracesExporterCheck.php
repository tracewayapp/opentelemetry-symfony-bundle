<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Sdk;

use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\SdkEnvironmentCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class TracesExporterCheck implements SdkEnvironmentCheckInterface
{
    private const KNOWN_EXPORTERS = ['otlp', 'zipkin', 'console', 'memory', 'none'];

    /** Exporters that come in a package of their own, which the bundle only suggests. */
    private const PACKAGES = [
        'otlp' => ['OpenTelemetry\\Contrib\\Otlp\\SpanExporterFactory', 'open-telemetry/exporter-otlp'],
        'zipkin' => ['OpenTelemetry\\Contrib\\Zipkin\\SpanExporterFactory', 'open-telemetry/exporter-zipkin'],
    ];

    public function name(): string
    {
        return 'traces_exporter';
    }

    public function label(): string
    {
        return 'OTEL_TRACES_EXPORTER is recognized';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Sdk;
    }

    public function run(CheckContext $context): CheckResult
    {
        $exporter = $context->env->get('OTEL_TRACES_EXPORTER') ?? 'otlp';

        if ('none' === $exporter) {
            return CheckResult::info(
                $this->name(),
                'OTEL_TRACES_EXPORTER = none (traces will be generated but not exported)',
                ['value' => 'none'],
            );
        }

        [$factory, $package] = self::PACKAGES[$exporter] ?? [null, null];
        if (null !== $factory && !class_exists($factory)) {
            return CheckResult::error(
                $this->name(),
                \sprintf('OTEL_TRACES_EXPORTER = %s, but %s is not installed', $exporter, $package),
                \sprintf('Run: composer require %s', $package),
                ['value' => $exporter, 'package' => $package],
            );
        }

        if (\in_array($exporter, self::KNOWN_EXPORTERS, true)) {
            return CheckResult::ok(
                $this->name(),
                \sprintf('OTEL_TRACES_EXPORTER = %s', $exporter),
                ['value' => $exporter],
            );
        }

        return CheckResult::error(
            $this->name(),
            \sprintf('OTEL_TRACES_EXPORTER = "%s" is not recognized', $exporter),
            \sprintf('Expected one of: %s. Unrecognized values silently disable export.', implode(', ', self::KNOWN_EXPORTERS)),
            ['value' => $exporter],
        );
    }
}
