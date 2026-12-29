<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use OpenTelemetry\API\Trace\SpanInterface;

/** @internal Store only private fingerprints, local pattern numbers and counts. */
final class QueryProfile
{
    /** @var array<string, array{id: int, count: int}> */
    private array $patterns = [];

    private int $events = 0;
    private int $skipped = 0;
    private int $dropped = 0;
    private int $slow = 0;
    private int $repeated = 0;
    private int $candidates = 0;
    private int $maxRepeat = 0;

    public function __construct(
        private readonly int $repeatThreshold,
        private readonly int $slowQueryMs,
        private readonly int $maxPatterns,
        private readonly int $maxEvents,
    ) {
    }

    public function record(SpanInterface $span, string $sql, string $system, ?string $database, int $nanoseconds, ?PreparedQuery $prepared = null): ?int
    {
        $operation = $prepared?->operation;
        $fingerprint = $prepared?->fingerprint;
        if (null === $operation) {
            // Bound work before tokenizing bulk inserts or very long IN clauses.
            $masked = \strlen($sql) <= SqlSummary::MAX_CACHED_SQL_LENGTH ? trim($prepared->masked ?? SqlSummary::maskLiterals($sql, $system)) : '';
            $operation = preg_match('/^(SELECT|INSERT|UPDATE|DELETE|MERGE|REPLACE|CALL)\b/i', $masked, $match) ? strtoupper($match[1]) : 'OTHER';
            $fingerprint = '' === $masked ? null : hash('xxh128', $system."\0".$database."\0".(preg_replace('/\s+/', ' ', $masked) ?? $masked));
            if (null !== $prepared) {
                $prepared->operation = $operation;
                $prepared->fingerprint = $fingerprint;
            }
        }
        $attributes = ['db.operation.name' => $operation];
        $pattern = $this->countPattern($fingerprint);
        if (null === $pattern) {
            $span->setAttribute('traceway.db.query.untracked', ++$this->skipped);
        } else {
            $attributes['traceway.db.query.pattern'] = $pattern['id'];
            $count = $pattern['count'];
            if ($count >= $this->repeatThreshold && $count > $this->maxRepeat) {
                $this->maxRepeat = $count;
                $span->setAttribute('traceway.db.query.max_repeat_count', $count);
            }
            if ($count === $this->repeatThreshold) {
                $span->setAttribute('traceway.db.query.repeated_patterns', ++$this->repeated);
                if ('SELECT' === $operation) {
                    $span->setAttribute('traceway.db.query.n_plus_one_candidates', ++$this->candidates);
                }
                $this->event($span, 'traceway.db.query.repeated', $attributes + [
                    'traceway.db.query.count' => $count,
                    'traceway.db.query.n_plus_one_candidate' => 'SELECT' === $operation,
                ]);
            }
        }
        if ($nanoseconds >= $this->slowQueryMs * 1_000_000) {
            $span->setAttribute('traceway.db.query.slow_count', ++$this->slow);
            $this->event($span, 'traceway.db.query.slow', $attributes + [
                'traceway.db.query.duration' => $nanoseconds / 1_000_000_000,
            ]);
        }

        return $pattern['id'] ?? null;
    }

    /** @return array{id: int, count: int}|null */
    private function countPattern(?string $fingerprint): ?array
    {
        if (null === $fingerprint) {
            return null;
        }

        if (!isset($this->patterns[$fingerprint])) {
            if (\count($this->patterns) >= $this->maxPatterns) {
                return null;
            }
            $this->patterns[$fingerprint] = ['id' => \count($this->patterns) + 1, 'count' => 0];
        }
        ++$this->patterns[$fingerprint]['count'];

        return $this->patterns[$fingerprint];
    }

    /** @param array<non-empty-string, string|bool|int|float> $attributes */
    private function event(SpanInterface $span, string $name, array $attributes): void
    {
        if ($this->events >= $this->maxEvents) {
            $span->setAttribute('traceway.db.query.events_dropped', ++$this->dropped);

            return;
        }
        ++$this->events;
        $span->addEvent($name, $attributes);
    }
}
