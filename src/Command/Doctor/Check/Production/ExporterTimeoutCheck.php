<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Production;

use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\ProductionCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\SdkEnvironmentCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class ExporterTimeoutCheck implements ProductionCheckInterface, SdkEnvironmentCheckInterface
{
    public function name(): string
    {
        return 'exporter_timeout';
    }

    public function label(): string
    {
        return 'OTLP export timeout';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Sdk;
    }

    public function run(CheckContext $context): CheckResult
    {
        $timeouts = [];
        foreach ($context->otlpProtocols() as $signal => $protocol) {
            $timeouts[$signal] = $context->otlpTimeoutMs($signal);
        }
        if ([] === $timeouts || $context->sdkDisabled()) {
            return CheckResult::skipped($this->name(), 'No active OTLP exporter.');
        }

        $details = ['timeout_ms' => $timeouts];
        if (\in_array(null, $timeouts, true)) {
            return CheckResult::error($this->name(), 'Invalid OTLP timeout.', 'Use positive integer milliseconds for the global and signal-specific OTLP timeouts.', $details);
        }

        if (max($timeouts) > 1000) {
            return CheckResult::warning(
                $this->name(),
                'At least one OTLP timeout exceeds 1,000 ms. Each signal can hold a PHP-FPM worker after the response.',
                'For a nearby Collector try OTEL_EXPORTER_OTLP_TIMEOUT=1000. Check signal-specific overrides and measure under load.',
                $details,
            );
        }

        return CheckResult::ok($this->name(), 'OTLP timeouts are at most 1,000 ms per attempt.', $details);
    }
}
