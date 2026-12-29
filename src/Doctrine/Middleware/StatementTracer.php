<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\FiberContext;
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

    /** @var array<string, \WeakReference<\Throwable>> Connection failures currently being handled by a runtime switch. */
    private static array $connectFailures = [];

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
    public function traceStatement(string $sql, \Closure $op, ?ContextInterface $parent = null, ?PreparedQuery $prepared = null): mixed
    {
        return $this->trace($sql, $op, MainSpanTotals::current($parent), $parent, $prepared);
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
        // A switch can query the same connection while DBAL is still handling its failure.
        if ('connect' === $operation && [] !== self::$connectFailures) {
            $failure = (self::$connectFailures[$this->connectionKey()] ?? null)?->get();
            if (null !== $failure) {
                throw $failure;
            }
        }

        // Successful connects never produce spans, so only consult the switch if the driver failed.
        $propagate = 'prepare' === $operation && $this->options->propagateContext;
        $trace = 'prepare' === $operation && ($propagate || null !== $this->options->switch) ? $this->shouldTrace($operation) : null;
        if (false === $trace) {
            return $op($sql);
        }

        $clock = Clock::getDefault();
        $start = $clock->now();

        try {
            return $op($propagate ? SqlComment::append($sql) : $sql);
        } catch (\Throwable $e) {
            $end = $clock->now();
            if ('connect' === $operation && null !== $this->options->switch) {
                $key = $this->connectionKey();
                self::$connectFailures[$key] = \WeakReference::create($e);
                try {
                    $trace = $this->shouldTrace($operation);
                } finally {
                    unset(self::$connectFailures[$key]);
                }
            }
            if ($trace ?? $this->shouldTrace($operation)) {
                $this->record($sql, $start, $end, $e, null);
            }

            throw $e;
        }
    }

    /** Each driver owns a single options object shared by its connection attempts. */
    private function connectionKey(): string
    {
        $fiber = \Fiber::getCurrent();

        return spl_object_id($this->options).':'.(null === $fiber ? 0 : spl_object_id($fiber));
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
    private function trace(string $sql, \Closure $op, ?MainSpanTotals $totals = null, ?ContextInterface $parent = null, ?PreparedQuery $prepared = null): mixed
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
                $pattern = $this->options->diagnostics?->record($sql, $this->dbSystem, $this->dbName, $duration, $prepared);
                ++$totals->queries;
                $totals->queryNanoseconds += $duration;
            }
            if (null !== $failure || $duration >= $this->options->minDurationMs * 1_000_000) {
                $this->record($sql, $start, $end, $failure, $pattern, $parent, $prepared);
            }
        }
    }

    private function record(string $sql, int $start, int $end, ?\Throwable $failure, ?int $pattern, ?ContextInterface $parent = null, ?PreparedQuery $prepared = null): void
    {
        if (false === $this->options->spanBudget?->tryAcquire()) {
            return;
        }

        $span = DbSpanBuilder::startSpan(
            $this->tracer ?? $this->getTracer(),
            $sql,
            $this->options->recordStatements,
            $this->dbSystem,
            $this->dbName,
            $this->serverAddress,
            $this->serverPort,
            $this->options->sanitizeStatements,
            $start,
            $this->options->maxStatementLength,
            $parent,
            $prepared,
        );
        if (null !== $pattern) {
            $span->setAttribute('traceway.db.query.pattern', $pattern);
        }
        if (null !== $failure) {
            DbSpanBuilder::recordFailure($span, $failure, $this->dbSystem);
        }
        $span->end($end);
    }

    public function shouldTrace(string $operation = 'query'): bool
    {
        return null !== $this->parentContext($operation);
    }

    /** Resolve the parent once for sampling, request totals and span creation. */
    public function parentContext(string $operation): ?ContextInterface
    {
        if (null !== \Fiber::getCurrent() && FiberContext::isUnbound()) {
            return null;
        }

        $context = Context::getCurrent();

        return !SampledOut::skipChild($context, $this->options->onlyWithParent)
            && (null === $this->options->switch || SwitchDecision::allows($this->options->switch, 'doctrine', strtolower($operation)))
            && ($this->tracer ?? $this->getTracer())->isEnabled() ? $context : null;
    }
}
