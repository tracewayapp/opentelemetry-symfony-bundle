<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\RateLimiter;

use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\Reservation;
use Traceway\OpenTelemetryBundle\Instrumentation\InternalOperation;

/** @internal */
final class TraceableLimiter implements LimiterInterface
{
    public function __construct(
        private readonly LimiterInterface $inner,
        private readonly InternalOperation $trace,
    ) {
    }

    public function consume(int $tokens = 1): RateLimit
    {
        return $this->trace->run(
            'rate_limiter.consume',
            fn (): RateLimit => $this->inner->consume($tokens),
            ['traceway.rate_limiter.tokens' => $tokens],
            static fn (RateLimit $limit): array => ['traceway.rate_limiter.accepted' => $limit->isAccepted()],
        );
    }

    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
    {
        return $this->trace->run(
            'rate_limiter.reserve',
            fn (): Reservation => $this->inner->reserve($tokens, $maxTime),
            ['traceway.rate_limiter.tokens' => $tokens],
        );
    }

    public function reset(): void
    {
        $this->trace->run('rate_limiter.reset', $this->inner->reset(...));
    }
}
