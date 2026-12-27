<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Cache;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;

/**
 * Extends {@see TraceableCachePool} for tag-aware cache pools,
 * adding a span for invalidateTags().
 */
class TraceableTagAwareCachePool extends TraceableCachePool implements TagAwareCacheInterface, TagAwareAdapterInterface
{
    protected TagAwareCacheInterface $tagAwarePool;

    public function __construct(
        CacheItemPoolInterface $pool,
        string $tracerName,
        string $poolName,
        bool $onlyWithParent = false,
        int $minDurationMs = 0,
        bool $psr6 = false,
        bool $redactKeys = false,
        bool $missesAreSpans = false,
        bool $active = true,
        ?InstrumentationSwitchInterface $switch = null,
    ) {
        if (!$pool instanceof TagAwareCacheInterface) {
            throw new \LogicException(\sprintf('Pool "%s" does not implement TagAwareCacheInterface.', $poolName));
        }

        parent::__construct($pool, $tracerName, $poolName, $onlyWithParent, $minDurationMs, $psr6, $redactKeys, $missesAreSpans, $active, $switch);
        $this->tagAwarePool = $pool;
    }

    public function invalidateTags(array $tags): bool
    {
        if (null === $this->operationContext('invalidate_tags')) {
            return $this->tagAwarePool->invalidateTags($tags);
        }

        $pool = $this->tagAwarePool;

        return $this->traced(
            'cache.invalidate_tags',
            $this->redactKeys ? ['cache.tags' => ['REDACTED']] : ['cache.tags' => array_values(array_map('strval', $tags))],
            static fn (): bool => $pool->invalidateTags($tags),
        );
    }
}
