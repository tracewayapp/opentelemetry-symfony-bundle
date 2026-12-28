<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use OpenTelemetry\API\Trace\SpanInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;

/** @internal Shared by all DBAL connections. A profile never retains a reference to its owning span. */
final class QueryDiagnostics
{
    /** @var \WeakMap<SpanInterface, QueryProfile> */
    private readonly \WeakMap $profiles;

    public function __construct(
        private readonly int $repeatThreshold = 5,
        private readonly int $slowQueryMs = 100,
        private readonly int $maxPatterns = 64,
        private readonly int $maxEvents = 16,
    ) {
        $this->profiles = new \WeakMap();
    }

    public function record(string $sql, string $system, ?string $database, int $nanoseconds, ?PreparedQuery $prepared = null): ?int
    {
        try {
            $span = MainSpan::current();
            if (null === $span || !$span->isRecording()) {
                return null;
            }
            $profile = $this->profiles[$span] ??= new QueryProfile(
                $this->repeatThreshold, $this->slowQueryMs, $this->maxPatterns, $this->maxEvents,
            );

            return $profile->record($span, $sql, $system, $database, $nanoseconds, $prepared);
        } catch (\Throwable) {
            // Diagnostics must not mask a database exception or change a successful result.
            return null;
        }
    }
}
