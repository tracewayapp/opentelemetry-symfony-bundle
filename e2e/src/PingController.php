<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\E2E;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Contracts\Cache\CacheInterface;
use Traceway\OpenTelemetryBundle\TracingInterface;

/** Needs nothing but the application itself, so it must answer whatever happens to the collector. */
final class PingController
{
    public function __construct(
        private readonly TracingInterface $tracing,
        private readonly CacheInterface $cache,
    ) {
    }

    public function __invoke(): JsonResponse
    {
        return new JsonResponse(['pong' => $this->tracing->trace('e2e.ping', fn (): string => $this->cache->get('e2e.ping', static fn (): string => 'pong'))]);
    }
}
