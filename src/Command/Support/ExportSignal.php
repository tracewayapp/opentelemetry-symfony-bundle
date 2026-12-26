<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Support;

/** @internal */
enum ExportSignal: string
{
    case Traces = 'traces';
    case Metrics = 'metrics';
    case Logs = 'logs';

    public function record(): string
    {
        return match ($this) {
            self::Traces => 'span',
            self::Metrics => 'metric point',
            self::Logs => 'log record',
        };
    }

    public function option(string $suffix): string
    {
        return 'OTEL_EXPORTER_OTLP_'.strtoupper($this->value).'_'.$suffix;
    }
}
