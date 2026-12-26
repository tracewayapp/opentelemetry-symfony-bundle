<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Production;

use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\ProductionCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class RuntimeCheck implements ProductionCheckInterface
{
    public function name(): string
    {
        return 'production_runtime';
    }

    public function label(): string
    {
        return 'Production runtime';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Runtime;
    }

    public function run(CheckContext $context): CheckResult
    {
        if (!$context->param('open_telemetry.enabled', true)) {
            return CheckResult::warning($this->name(), 'Traceway instrumentation is disabled.', 'Check open_telemetry.enabled and rebuild the deployment container.');
        }

        if ($context->param('kernel.debug')) {
            return CheckResult::warning($this->name(), 'Symfony debug mode is enabled.', 'Run with APP_ENV=prod APP_DEBUG=0 using your deployment environment.');
        }

        return CheckResult::info(
            $this->name(),
            'Symfony debug mode is off. This report checks '.\PHP_SAPI.'. For PHP-FPM, verify OTEL_* variables in the pool, loaded extensions and OPcache in a web request.',
            ['sapi' => \PHP_SAPI, 'php' => \PHP_VERSION],
        );
    }
}
