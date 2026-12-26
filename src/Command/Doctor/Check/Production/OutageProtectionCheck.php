<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Production;

use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\ProductionCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\SdkEnvironmentCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class OutageProtectionCheck implements ProductionCheckInterface, SdkEnvironmentCheckInterface
{
    public function name(): string
    {
        return 'outage_protection';
    }

    public function label(): string
    {
        return 'Collector outage protection';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Sdk;
    }

    public function run(CheckContext $context): CheckResult
    {
        $seconds = $context->cooldowns();
        if ([] === $seconds) {
            return CheckResult::skipped($this->name(), 'No active OTLP/HTTP exporter.');
        }

        if (\in_array(null, $seconds, true)) {
            return CheckResult::warning(
                $this->name(),
                'OTLP/HTTP outage protection is inactive.',
                'For PHP-FPM consider open_telemetry.sdk.outage_protection.enabled to discard batches during Collector outages.',
            );
        }

        $details = ['remaining_seconds' => $seconds];
        if (max($seconds) > 0) {
            return CheckResult::warning(
                $this->name(),
                \sprintf('OTLP/HTTP exports are paused for up to %d more seconds.', max($seconds)),
                'Check the receiver, credentials and path. An HTTP probe does not resume paused exports.',
                $details,
            );
        }

        return CheckResult::ok($this->name(), 'Outage protection is enabled. No active cooldown was found.', $details);
    }
}
