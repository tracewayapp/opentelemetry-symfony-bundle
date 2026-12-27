<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Lock;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Symfony\Component\Lock\SharedLockInterface;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;

/** @internal */
final class TraceableLock implements SharedLockInterface
{
    use TracerAwareTrait;

    public function __construct(
        private readonly SharedLockInterface $inner,
        private readonly string $tracerName,
    ) {
    }

    public function acquire(bool $blocking = false): bool
    {
        return $this->acquireLock($blocking, false);
    }

    public function acquireRead(bool $blocking = false): bool
    {
        return $this->acquireLock($blocking, true);
    }

    private function acquireLock(bool $blocking, bool $read): bool
    {
        if (FiberContext::isUnbound()) {
            return $read ? $this->inner->acquireRead($blocking) : $this->inner->acquire($blocking);
        }

        $context = Context::getCurrent();
        $parent = Span::fromContext($context);
        if (!$parent->getContext()->isValid() || SampledOut::is($parent) || LongRunningCommandSpan::isCurrent($context)) {
            return $read ? $this->inner->acquireRead($blocking) : $this->inner->acquire($blocking);
        }

        $start = Clock::getDefault()->now();
        $acquired = false;
        $failure = null;
        try {
            return $acquired = $read ? $this->inner->acquireRead($blocking) : $this->inner->acquire($blocking);
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            // A failed exporter must never turn a successful acquisition into an application error.
            try {
                $end = Clock::getDefault()->now();
                $span = $this->getTracer()->spanBuilder('lock.acquire')
                    ->setStartTimestamp($start)
                    ->setAttribute('traceway.lock.mode', $read ? 'read' : 'write')
                    ->setAttribute('traceway.lock.blocking', $blocking)
                    ->setAttribute('traceway.lock.acquired', $acquired)
                    ->startSpan();
                if (null !== $failure) {
                    // Store exceptions can include the resource name.
                    $span->setAttribute(ErrorAttributes::ERROR_TYPE, $failure::class)->setStatus(StatusCode::STATUS_ERROR);
                }
                $span->end($end);
            } catch (\Throwable) {
            }
        }
    }

    public function refresh(?float $ttl = null): void
    {
        $this->inner->refresh($ttl);
    }

    public function isAcquired(): bool
    {
        return $this->inner->isAcquired();
    }

    public function release(): void
    {
        $this->inner->release();
    }

    public function isExpired(): bool
    {
        return $this->inner->isExpired();
    }

    public function getRemainingLifetime(): ?float
    {
        return $this->inner->getRemainingLifetime();
    }
}
