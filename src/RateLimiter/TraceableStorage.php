<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\RateLimiter;

use Symfony\Component\RateLimiter\LimiterStateInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\InternalOperation;

/** @internal Older Symfony versions expose a final factory and only allow a storage decorator. */
final class TraceableStorage implements StorageInterface
{
    public function __construct(
        private readonly StorageInterface $inner,
        private readonly InternalOperation $trace,
    ) {
    }

    public function fetch(string $limiterStateId): ?LimiterStateInterface
    {
        return $this->trace->run('rate_limiter.storage.fetch', fn (): ?LimiterStateInterface => $this->inner->fetch($limiterStateId));
    }

    public function save(LimiterStateInterface $limiterState): void
    {
        $this->trace->run('rate_limiter.storage.save', function () use ($limiterState): void {
            $this->inner->save($limiterState);
        });
    }

    public function delete(string $limiterStateId): void
    {
        $this->trace->run('rate_limiter.storage.delete', function () use ($limiterStateId): void {
            $this->inner->delete($limiterStateId);
        });
    }
}
