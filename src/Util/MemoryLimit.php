<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

/** @internal */
final class MemoryLimit
{
    private const HEADROOM = 8 * 1024 * 1024;
    private const EXHAUSTED_PREFIX = 'Allowed memory size of ';

    /** What filled the memory is still allocated at shutdown, and ending and exporting telemetry takes some more. */
    public static function raiseIfExhausted(): void
    {
        $error = error_get_last();
        if (\E_ERROR !== ($error['type'] ?? null) || !str_starts_with($error['message'], self::EXHAUSTED_PREFIX)) {
            return;
        }

        // Compiling a regular expression can exhaust the remaining memory.
        $limit = (int) substr($error['message'], \strlen(self::EXHAUSTED_PREFIX));
        if ($limit > 0) {
            @ini_set('memory_limit', (string) ($limit + self::HEADROOM));
        }
    }
}
