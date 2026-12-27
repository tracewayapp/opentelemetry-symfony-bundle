<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpanTotals;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\Instrumentation\SwitchDecision;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;

/**
 * Traces what one connection does, for the DBAL 3 and DBAL 4 variants of its wrappers.
 *
 * @internal
 */
final class StatementTracer
{
    use TracerAwareTrait;

    private readonly string $tracerName;

    public function __construct(
        private readonly DbTracingOptions $options,
        private readonly string $dbSystem,
        private readonly ?string $dbName,
        private readonly ?string $serverAddress,
        private readonly ?int $serverPort,
    ) {
        $this->tracerName = $options->tracerName;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $op
     *
     * @return T
     */
    public function traceStatement(string $sql, \Closure $op): mixed
    {
        return $this->trace($sql, $op, MainSpanTotals::current());
    }

    /**
     * @template T
     *
     * @param \Closure(): T $op
     *
     * @return T
     */
    public function transaction(string $command, \Closure $op): mixed
    {
        return $this->shouldTrace($command) ? $this->trace($command, $op) : $op();
    }

    /**
     * For connecting and preparing, which are only worth a span when they fail.
     *
     * @template T
     *
     * @param 'connect'|'prepare' $operation
     * @param \Closure(string): T $op
     *
     * @return T
     */
    public function onlyFailure(string $operation, string $sql, \Closure $op): mixed
    {
        // Without a switch or SQL comments, defer the decision until an error occurs.
        $propagate = 'prepare' === $operation && $this->options->propagateContext;
        $trace = $propagate || null !== $this->options->switch ? $this->shouldTrace($operation) : null;
        if (false === $trace) {
            return $op($sql);
        }

        $clock = Clock::getDefault();
        $start = $clock->now();

        try {
            return $op($propagate ? SqlComment::append($sql) : $sql);
        } catch (\Throwable $e) {
            if ($trace ?? $this->shouldTrace($operation)) {
                $this->record($sql, $start, $clock->now(), $e, null);
            }

            throw $e;
        }
    }

    /** Called only after shouldTrace() has approved the operation. */
    public function withContext(string $sql): string
    {
        return $this->options->propagateContext ? SqlComment::append($sql) : $sql;
    }

    /**
     * @template T
     *
     * @param \Closure(): T $op
     *
     * @return T
     */
    private function trace(string $sql, \Closure $op, ?MainSpanTotals $totals = null): mixed
    {
        $clock = Clock::getDefault();
        $start = $clock->now();
        $failure = null;

        try {
            return $op();
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            $end = $clock->now();
            $duration = $end - $start;
            $pattern = null;
            if (null !== $totals) {
                Capture::current()?->statement($sql, $this->dbSystem, $duration);
                $pattern = $this->options->diagnostics?->record($sql, $this->dbSystem, $this->dbName, $duration);
                ++$totals->queries;
                $totals->queryNanoseconds += $duration;
            }
            if (null !== $failure || $duration >= $this->options->minDurationMs * 1_000_000) {
                $this->record($sql, $start, $end, $failure, $pattern);
            }
        }
    }

    private function record(string $sql, int $start, int $end, ?\Throwable $failure, ?int $pattern): void
    {
        if (false === $this->options->spanBudget?->tryAcquire()) {
            return;
        }

        $span = $this->startSpan($sql, $start);
        if (null !== $pattern) {
            $span->setAttribute('traceway.db.query.pattern', $pattern);
        }
        if (null !== $failure) {
            DbSpanBuilder::recordFailure($span, $failure, $this->dbSystem);
        }
        $span->end($end);
    }

    private function startSpan(string $sql, int $startTimestamp): SpanInterface
    {
        return DbSpanBuilder::startSpan(
            $this->getTracer(),
            $sql,
            $this->options->recordStatements,
            $this->dbSystem,
            $this->dbName,
            $this->serverAddress,
            $this->serverPort,
            $this->options->sanitizeStatements,
            $startTimestamp,
            $this->options->maxStatementLength,
        );
    }

    /** Check before allocating a closure for a query or prepared statement. */
    public function shouldTrace(string $operation = 'query'): bool
    {
        if (FiberContext::isUnbound()) {
            return false;
        }

        $context = Context::getCurrent();
        $parent = Span::fromContext($context);

        return !SampledOut::is($parent)
            && (!$this->options->onlyWithParent || ($parent->getContext()->isValid() && !LongRunningCommandSpan::isCurrent($context)))
            && (null === $this->options->switch || SwitchDecision::allows($this->options->switch, 'doctrine', strtolower($operation)))
            && $this->isEnabled();
    }
}
