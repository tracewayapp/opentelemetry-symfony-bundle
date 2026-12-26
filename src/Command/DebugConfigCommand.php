<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckRunner;

#[AsCommand(name: 'traceway:debug:config', description: 'Show selected bundle and SDK settings without secrets')]
final class DebugConfigCommand extends DiagnosticCommand
{
    public function __construct(private readonly CheckRunner $runner)
    {
        parent::__construct();
    }

    protected function report(InputInterface $input): array
    {
        $context = $this->runner->context(true);
        $settings = ['enabled' => (bool) $context->param('open_telemetry.enabled', true)];
        foreach (['traces.enabled', 'metrics.enabled', 'logs.export.enabled', 'logs.correlation.enabled', 'traces.record_user_id', 'traces.lock.enabled', 'traces.rate_limiter.enabled', 'traces.notifier.enabled'] as $key) {
            $settings[$key] = (bool) $context->param('open_telemetry.'.$key, false);
        }
        $settings['traces.cache.redact_keys'] = (bool) $context->param('open_telemetry.cache_redact_keys', true);
        $settings['metrics.health'] = $context->params->has('open_telemetry.health_meter');
        $settings['sdk.config_file'] = $context->env->has('OTEL_CONFIG_FILE');
        if (!$settings['sdk.config_file']) {
            $settings['sdk.disabled'] = $context->sdkDisabled();
            $settings['sdk.service_name_set'] = $context->env->has('OTEL_SERVICE_NAME');
            $protocols = $context->otlpProtocols();
            $cooldowns = $context->cooldowns();
            foreach (['traces', 'metrics', 'logs'] as $signal) {
                $settings[$signal.'.otlp'] = isset($protocols[$signal]);
                if (isset($protocols[$signal])) {
                    $settings[$signal.'.otlp.protocol'] = $protocols[$signal];
                    $settings[$signal.'.otlp.timeout_ms'] = $context->otlpTimeoutMs($signal);
                    if (\array_key_exists($signal, $cooldowns)) {
                        $settings[$signal.'.otlp.cooldown_remaining_seconds'] = $cooldowns[$signal];
                    }
                }
            }
        }

        return [self::SUCCESS, 'Traceway configuration for this CLI process', $settings];
    }
}
