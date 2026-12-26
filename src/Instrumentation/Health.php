<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\CounterInterface;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

/** @internal Exporters can run while recording telemetry. Never recurse or attach payloads. */
final class Health
{
    private static ?string $meter = null;
    private static ?CounterInterface $counter = null;
    private static bool $busy = false;

    public static function configure(?string $meter): void
    {
        self::$meter = $meter;
        self::$counter = null;
    }

    /** @param non-empty-string $reason */
    public static function record(string $reason): void
    {
        if (null === self::$meter || self::$busy) {
            return;
        }

        self::$busy = true;
        try {
            self::$counter ??= Globals::meterProvider()->getMeter(self::$meter, OpenTelemetryBundle::version(), OpenTelemetryBundle::SCHEMA_URL)
                ->createCounter('traceway.instrumentation.events', '{event}');
            self::$counter->add(1, ['traceway.reason' => $reason]);
        } catch (\Throwable) {
        } finally {
            self::$busy = false;
        }
    }
}
