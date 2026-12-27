<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\RateLimiter;

use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\InternalOperation;

/** @internal Only registered for Symfony's named factory interfaces, introduced in 7.3. */
final class TraceableRateLimiterFactory implements RateLimiterFactoryInterface
{
    public function __construct(
        private readonly RateLimiterFactoryInterface $inner,
        private readonly InternalOperation $trace,
    ) {
    }

    public function create(?string $key = null): LimiterInterface
    {
        return new TraceableLimiter($this->inner->create($key), $this->trace);
    }
}
