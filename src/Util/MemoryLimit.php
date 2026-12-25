<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

/** @internal */
final class MemoryLimit
{
    private const HEADROOM = 8 * 1024 * 1024;

    /** What filled the memory is still allocated at shutdown, and ending and exporting telemetry takes some more. */
    public static function raiseIfExhausted(): void
    {
        if (1 === preg_match('/^Allowed memory size of (\d+) bytes/', error_get_last()['message'] ?? '', $limit)) {
            @ini_set('memory_limit', (string) ((int) $limit[1] + self::HEADROOM));
        }
    }
}
