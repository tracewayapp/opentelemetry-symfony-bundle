<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Cache;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpanTotals;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\Instrumentation\SwitchDecision;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;

/**
 * Decorates a Symfony cache pool to create INTERNAL spans for cache operations.
 *
 * PSR-6 instrumentation is opt-in. Bulk reads preserve lazy iteration.
 *
 * Implements AdapterInterface so Symfony's profiler TraceableAdapter
 * can safely wrap this decorator in dev mode.
 */
class TraceableCachePool implements CacheInterface, AdapterInterface, PruneableInterface, ResetInterface
{
    use TracerAwareTrait {
        getTracer as protected;
    }

    // Subclasses may override traced(). Only skip its callbacks for the bundle's own decorators.
    private const BUILTIN_POOLS = [
        self::class,
        TraceableTagAwareCachePool::class,
        TraceableNamespacedCachePool::class,
        TraceableNamespacedTagAwareCachePool::class,
    ];

    private readonly bool $builtIn;

    protected CacheItemPoolInterface $pool;

    public function __construct(
        CacheItemPoolInterface $pool,
        protected readonly string $tracerName,
        protected readonly string $poolName,
        private readonly bool $onlyWithParent = false,
        private readonly int $minDurationMs = 0,
        private readonly bool $psr6 = false,
        protected readonly bool $redactKeys = false,
        private readonly bool $missesAreSpans = false,
        private readonly bool $active = true,
        private readonly ?InstrumentationSwitchInterface $switch = null,
    ) {
        $this->pool = $pool;
        $this->builtIn = \in_array(static::class, self::BUILTIN_POOLS, true);
    }

    /**
     * @param array<mixed>|null &$metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        if (!$this->pool instanceof CacheInterface) {
            throw new \LogicException(\sprintf('Pool "%s" (%s) must implement %s.', $this->poolName, $this->pool::class, CacheInterface::class));
        }

        if (null === $parent = $this->operationContext('get')) {
            return $this->pool->get($key, $callback, $beta, $metadata);
        }

        $hit = true;
        $wrappedCallback = static function (ItemInterface $item, bool &$save) use ($callback, &$hit): mixed {
            $hit = false;

            return $callback($item, $save);
        };
        if ($this->builtIn) {
            // Most hits finish below the threshold. Build attributes only for a span we will emit.
            if ($this->minDurationMs > 0 && !Capture::current()?->cache) {
                $clock = Clock::getDefault();
                $start = $clock->now();
                try {
                    $result = $this->pool->get($key, $wrappedCallback, $beta, $metadata);
                } catch (\Throwable $e) {
                    $this->recordTimed('cache.get', $this->keyAttributes($key), $start, $clock->now(), $e);

                    throw $e;
                }

                $end = $clock->now();
                self::countHit($hit, $parent);
                if ((!$hit && $this->missesAreSpans) || $end - $start >= $this->minDurationMs * 1_000_000) {
                    $this->recordTimed('cache.get', $this->keyAttributes($key) + ['cache.hit' => $hit], $start, $end);
                }

                return $result;
            }

            $span = ($this->tracer ?? $this->getTracer())->spanBuilder('cache.get')
                ->setParent($parent)
                ->setAttribute('cache.pool', $this->poolName)
                ->setAttribute('cache.key', $this->redactKeys ? 'REDACTED' : $key)
                ->startSpan();
            $open = OpenSpan::activate($this, $span, parent: $parent);
            try {
                $result = $this->pool->get($key, $wrappedCallback, $beta, $metadata);
                self::countHit($hit, $parent);
                $span->setAttribute('cache.hit', $hit);

                return $result;
            } catch (\Throwable $e) {
                SpanFailure::record($span, $e);

                throw $e;
            } finally {
                $open->end();
            }
        }
        $pool = $this->pool;

        return $this->traced('cache.get', $this->keyAttributes($key), static function () use ($pool, $key, $wrappedCallback, $beta, &$metadata): mixed {
            return $pool->get($key, $wrappedCallback, $beta, $metadata);
        }, static function () use (&$hit): array {
            return self::hit($hit);
        });
    }

    public function delete(string $key): bool
    {
        if (!$this->pool instanceof CacheInterface) {
            throw new \LogicException(\sprintf('Pool "%s" (%s) must implement %s.', $this->poolName, $this->pool::class, CacheInterface::class));
        }

        if (null === $this->operationContext('delete')) {
            return $this->pool->delete($key);
        }

        $pool = $this->pool;

        return $this->traced('cache.delete', $this->keyAttributes($key), static fn (): bool => $pool->delete($key));
    }

    /** @return array{'cache.hit': bool} */
    private static function hit(bool $hit): array
    {
        self::countHit($hit);

        return ['cache.hit' => $hit];
    }

    private static function countHit(bool $hit, ?ContextInterface $parent = null): void
    {
        if (null !== $totals = MainSpanTotals::current($parent)) {
            $hit ? ++$totals->cacheHits : ++$totals->cacheMisses;
        }
    }

    /** @return array{'cache.key': string} */
    private function keyAttributes(mixed $key): array
    {
        return ['cache.key' => $this->redactKeys || !\is_string($key) ? 'REDACTED' : $key];
    }

    public function getItem(mixed $key): CacheItem
    {
        $item = $this->psr6 && null !== $this->operationContext('get_item')
            ? $this->traced('cache.get_item', $this->keyAttributes($key), fn () => $this->pool->getItem($key), static fn (CacheItemInterface $item): array => self::hit($item->isHit()))
            : $this->pool->getItem($key);

        // AdapterInterface::getItem() must return CacheItem; only Symfony adapters can be decorated.
        return $item instanceof CacheItem ? $item : throw new \LogicException(\sprintf('Pool "%s" (%s) returned %s; decorated pools must be Symfony cache adapters producing %s.', $this->poolName, $this->pool::class, get_debug_type($item), CacheItem::class));
    }

    /**
     * @return iterable<string, CacheItem>
     */
    public function getItems(array $keys = []): iterable
    {
        /** @var iterable<string, CacheItem> */
        return $this->psr6 && null !== $this->operationContext('get_items')
            ? $this->traced('cache.get_items', ['cache.key.count' => \count($keys)], fn () => $this->pool->getItems($keys))
            : $this->pool->getItems($keys);
    }

    public function hasItem(mixed $key): bool
    {
        return $this->psr6 && null !== $this->operationContext('has_item')
            ? $this->traced('cache.has_item', $this->keyAttributes($key), fn () => $this->pool->hasItem($key), self::hit(...))
            : $this->pool->hasItem($key);
    }

    public function clear(string $prefix = ''): bool
    {
        if (null === $this->operationContext('clear')) {
            return $this->pool instanceof AdapterInterface
                ? $this->pool->clear($prefix)
                : $this->pool->clear();
        }

        $pool = $this->pool;

        return $this->traced('cache.clear', [], static fn (): bool => $pool instanceof AdapterInterface
            ? $pool->clear($prefix)
            : $pool->clear());
    }

    public function deleteItem(string $key): bool
    {
        return $this->psr6 && null !== $this->operationContext('delete_item')
            ? $this->traced('cache.delete_item', $this->keyAttributes($key), fn () => $this->pool->deleteItem($key))
            : $this->pool->deleteItem($key);
    }

    public function deleteItems(array $keys): bool
    {
        return $this->psr6 && null !== $this->operationContext('delete_items')
            ? $this->traced('cache.delete_items', ['cache.key.count' => \count($keys)], fn () => $this->pool->deleteItems($keys))
            : $this->pool->deleteItems($keys);
    }

    public function save(CacheItemInterface $item): bool
    {
        return $this->psr6 && null !== $this->operationContext('save')
            ? $this->traced('cache.save', $this->keyAttributes($item->getKey()), fn () => $this->pool->save($item))
            : $this->pool->save($item);
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->psr6 && null !== $this->operationContext('save_deferred')
            ? $this->traced('cache.save_deferred', $this->keyAttributes($item->getKey()), fn () => $this->pool->saveDeferred($item))
            : $this->pool->saveDeferred($item);
    }

    public function commit(): bool
    {
        return $this->psr6 && null !== $this->operationContext('commit')
            ? $this->traced('cache.commit', [], fn () => $this->pool->commit())
            : $this->pool->commit();
    }

    public function prune(): bool
    {
        return $this->pool instanceof PruneableInterface ? $this->pool->prune() : false;
    }

    /** Symfony 8.2 passes true at shutdown, for the pool to close its connection. */
    public function reset(/* bool $shutdown = false */): void
    {
        $this->resetTracer();

        if ($this->pool instanceof ResetInterface) {
            $this->pool->reset(...\func_get_args());
        }
    }

    /**
     * @template T
     *
     * @param non-empty-string                                                   $spanName
     * @param array<non-empty-string, mixed>                                     $attributes
     * @param \Closure(): T                                                      $op
     * @param (\Closure(T): array<non-empty-string, bool|int|float|string>)|null $outcome    what is known once the operation succeeded
     *
     * @return T
     */
    protected function traced(string $spanName, array $attributes, \Closure $op, ?\Closure $outcome = null): mixed
    {
        // Without a minimum duration every operation gets a span, so it can be the parent of what a miss runs.
        if (0 === $this->minDurationMs || Capture::current()?->cache) {
            $parent = Context::getCurrent();
            $span = $this->getTracer()
                ->spanBuilder($spanName)
                ->setParent($parent)
                ->setSpanKind(SpanKind::KIND_INTERNAL)
                ->setAttribute('cache.pool', $this->poolName)
                ->setAttributes($attributes)
                ->startSpan();
            $open = OpenSpan::activate($this, $span, parent: $parent);

            try {
                $result = $op();
                if (null !== $outcome) {
                    $span->setAttributes($outcome($result));
                }

                return $result;
            } catch (\Throwable $e) {
                SpanFailure::record($span, $e);

                throw $e;
            } finally {
                $open->end();
            }
        }

        $clock = Clock::getDefault();
        $start = $clock->now();
        $failure = null;

        try {
            $result = $op();
            $attributes += null === $outcome ? [] : $outcome($result);

            return $result;
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            $end = $clock->now();
            if (null !== $failure || ($this->missesAreSpans && false === ($attributes['cache.hit'] ?? null)) || $end - $start >= $this->minDurationMs * 1_000_000) {
                $this->recordTimed($spanName, $attributes, $start, $end, $failure);
            }
        }
    }

    /**
     * @param non-empty-string               $spanName
     * @param array<non-empty-string, mixed> $attributes
     */
    private function recordTimed(string $spanName, array $attributes, int $start, int $end, ?\Throwable $failure = null): void
    {
        $span = $this->getTracer()->spanBuilder($spanName)
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setStartTimestamp($start)
            ->setAttribute('cache.pool', $this->poolName)
            ->setAttributes($attributes)
            ->startSpan();
        if (null !== $failure) {
            SpanFailure::record($span, $failure);
        }
        $span->end($end);
    }

    /** Preserve custom isEnabled() overrides while resolving the parent only once on built-in pools. */
    protected function operationContext(string $operation): ?ContextInterface
    {
        if (!$this->active) {
            return null;
        }

        $parent = $this->builtIn ? $this->enabledContext() : ($this->isEnabled() ? Context::getCurrent() : null);
        if (null !== $parent && null !== $this->switch && !SwitchDecision::allows($this->switch, 'cache', $operation)) {
            return null;
        }

        return $parent;
    }

    protected function isEnabled(): bool
    {
        return null !== $this->enabledContext();
    }

    private function enabledContext(): ?ContextInterface
    {
        if (FiberContext::isUnbound()) {
            return null;
        }

        $context = Context::getCurrent();
        $parent = Span::fromContext($context);

        if (SampledOut::is($parent) || ($this->onlyWithParent && (!$parent->getContext()->isValid() || LongRunningCommandSpan::isCurrent($context)))) {
            return null;
        }

        return ($this->tracer ?? $this->getTracer())->isEnabled() ? $context : null;
    }
}
