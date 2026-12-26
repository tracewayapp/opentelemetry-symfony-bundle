<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Production;

use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\ProductionCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class LogCorrelationCheck implements ProductionCheckInterface
{
    public function name(): string
    {
        return 'log_correlation';
    }

    public function label(): string
    {
        return 'Trace context in Monolog records';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Bundle;
    }

    public function run(CheckContext $context): CheckResult
    {
        if (!$context->param('open_telemetry.traces.enabled') || !class_exists(\Monolog\Logger::class)) {
            return CheckResult::skipped($this->name(), 'Log correlation needs tracing and Monolog.');
        }

        if (!$context->param('open_telemetry.logs.correlation.enabled')) {
            return CheckResult::warning($this->name(), 'Trace IDs are disabled in Monolog records.', 'Enable open_telemetry.logs.correlation and include extra.trace_id and extra.span_id in your formatter.');
        }

        $bundles = $context->param('kernel.bundles', []);
        if (!\is_array($bundles) || !isset($bundles['MonologBundle'])) {
            return CheckResult::warning($this->name(), 'MonologBundle is missing. The trace context processor may be unused.', 'Register MonologBundle or attach the trace context processor to your logger manually.');
        }

        return CheckResult::ok($this->name(), 'The Monolog trace context processor is enabled. It adds IDs while a span is active.');
    }
}
