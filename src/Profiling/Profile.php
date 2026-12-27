<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Profiling;

/** A complete pprof payload with no references to the request or span. */
final class Profile
{
    /** @param array<string, string> $labels */
    public function __construct(
        public readonly string $body,
        public readonly string $application,
        public readonly array $labels,
        public readonly int $startNanoseconds,
        public readonly int $durationNanoseconds,
    ) {
    }
}
