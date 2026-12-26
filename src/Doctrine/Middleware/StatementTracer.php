<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Context;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpanTotals;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

/**
 * Traces what one connection does, for the DBAL 3 and DBAL 4 variants of its wrappers.
 *
 * @internal
 */
final class StatementTracer
{
    private ?TracerInterface $tracer = null;
    private ?bool $enabled = null;

    public function __construct(
        private readonly DbTracingOptions $options,
        private readonly string $dbSystem,
        private readonly ?string $dbName,
        private readonly ?string $serverAddress,
        private readonly ?int $serverPort,
    ) {
    }

    /**
     * @template T
     *
     * @param \Closure(): T $op
     *
     * @return T
     */
    public function statement(string $sql, \Closure $op): mixed
    {
        return $this->shouldTrace() ? $this->trace($sql, $op, MainSpanTotals::current()) : $op();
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
        return $this->shouldTrace() ? $this->trace($command, $op) : $op();
    }

    /**
     * For connecting and preparing, which are only worth a span when they fail.
     *
     * @template T
     *
     * @param \Closure(): T $op
     *
     * @return T
     */
    public function onlyFailure(string $sql, \Closure $op): mixed
    {
        $start = Clock::getDefault()->now();

        try {
            return $op();
        } catch (\Throwable $e) {
            if ($this->shouldTrace()) {
                $span = $this->startSpan($sql, $start);
                DbSpanBuilder::recordFailure($span, $e, $this->dbSystem);
                $span->end();
            }

            throw $e;
        }
    }

    /** The statement as it is sent: with the trace context in a comment, when that is wanted. */
    public function withContext(string $sql): string
    {
        return $this->options->propagateContext && $this->shouldTrace() ? SqlComment::append($sql) : $sql;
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
        $start = Clock::getDefault()->now();
        $failure = null;

        try {
            return $op();
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            $end = Clock::getDefault()->now();
            if (null !== $totals) {
                Capture::current()?->statement($sql, $this->dbSystem, $end - $start);
                ++$totals->queries;
                $totals->queryNanoseconds += $end - $start;
            }
            if (null !== $failure || $end - $start >= $this->options->minDurationMs * 1_000_000) {
                $this->record($sql, $start, $end, $failure);
            }
        }
    }

    private function record(string $sql, int $start, int $end, ?\Throwable $failure): void
    {
        if (false === $this->options->spanBudget?->tryAcquire()) {
            return;
        }

        $span = $this->startSpan($sql, $start);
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

    private function shouldTrace(): bool
    {
        if (!$this->enabled ??= $this->getTracer()->isEnabled()) {
            return false;
        }

        $context = Context::getCurrent();
        $parent = Span::fromContext($context);
        if (SampledOut::is($parent)) {
            return false;
        }

        // A worker command's span is active for as long as it runs, but is no unit of work: queries right under it are the poll loop.
        return !$this->options->onlyWithParent || ($parent->getContext()->isValid() && !LongRunningCommandSpan::isCurrent($context));
    }

    private function getTracer(): TracerInterface
    {
        return $this->tracer ??= Globals::tracerProvider()->getTracer(
            $this->options->tracerName,
            OpenTelemetryBundle::version(),
            OpenTelemetryBundle::SCHEMA_URL,
        );
    }
}
