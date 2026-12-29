<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\ContextInterface;

/**
 * What the operations below a request, command or message add up to, including those without a span of their own.
 *
 * @internal
 */
final class MainSpanTotals
{
    /** @var \WeakMap<SpanInterface, self>|null */
    private static ?\WeakMap $bySpan = null;

    public int $spans = 1;
    public int $dropped = 0;
    public int $queries = 0;
    public int $queryNanoseconds = 0;
    public int $cacheHits = 0;
    public int $cacheMisses = 0;

    /** Null when nothing records what is going on. */
    public static function current(?ContextInterface $context = null): ?self
    {
        $main = null === $context ? MainSpan::current() : MainSpan::fromContext($context);
        if (null === $main || !$main->isRecording()) {
            return null;
        }

        return self::forSpan($main);
    }

    public static function forSpan(SpanInterface $main): self
    {
        self::$bySpan ??= new \WeakMap();

        return self::$bySpan[$main] ??= new self();
    }

    /** Called once, right before the span ends. */
    public static function writeTo(SpanInterface $span): void
    {
        $totals = self::$bySpan[$span] ?? null;
        if (null === $totals) {
            return;
        }

        if ($totals->dropped > 0) {
            $span->setAttribute('traceway.spans_dropped', $totals->dropped);
        }
        if ($totals->queries > 0) {
            $span->setAttribute('traceway.db.query.count', $totals->queries);
            $span->setAttribute('traceway.db.query.duration', $totals->queryNanoseconds / 1_000_000_000);
        }
        if ($totals->cacheHits + $totals->cacheMisses > 0) {
            $span->setAttribute('traceway.cache.hits', $totals->cacheHits);
            $span->setAttribute('traceway.cache.misses', $totals->cacheMisses);
        }
    }
}
