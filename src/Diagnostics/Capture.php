<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Diagnostics;

use OpenTelemetry\API\Trace\SpanInterface;
use Traceway\OpenTelemetryBundle\Ai\ContentRecorder;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\SqlSummary;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/** @internal Diagnostic privileges follow the local request span, never incoming or outgoing baggage. */
final class Capture
{
    /** @var \WeakMap<SpanInterface, self>|null */
    private static ?\WeakMap $sessions = null;

    private int $dropped = 0;
    private readonly int $limit;

    public function __construct(
        public readonly bool $kernel,
        public readonly bool $cache,
        public readonly ?ContentRecorder $ai,
        private int $remaining,
    ) {
        $this->limit = $remaining;
    }

    public function attach(SpanInterface $span): void
    {
        self::$sessions ??= new \WeakMap();
        self::$sessions[$span] = $this;
    }

    public static function current(): ?self
    {
        if (null === self::$sessions || null === ($span = MainSpan::current()) || !$span->isRecording()) {
            return null;
        }

        return self::$sessions[$span] ?? null;
    }

    public static function detach(SpanInterface $span): void
    {
        unset(self::$sessions[$span]);
    }

    public function statement(string $sql, string $system, int $duration): void
    {
        if (0 === $this->limit) {
            return;
        }
        $span = MainSpan::current();
        if ($this->remaining < 1) {
            $span?->setAttribute('traceway.db.capture_dropped', ++$this->dropped);

            return;
        }
        --$this->remaining;
        $span?->addEvent('traceway.db.query', [
            'db.system.name' => $system,
            'db.query.text' => Utf8::cut(SqlSummary::maskLiterals($sql, $system), 2048),
            'traceway.db.query.duration' => $duration / 1e9,
        ]);
    }
}
