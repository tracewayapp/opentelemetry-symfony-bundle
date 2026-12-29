<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Cache;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Cache\TraceableCachePool;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class TraceableCachePoolTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testInactivePoolDelegatesWithoutConsultingTheSwitch(): void
    {
        $switch = $this->createMock(InstrumentationSwitchInterface::class);
        $switch->expects(self::never())->method('isActive');
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'app', psr6: true, active: false, switch: $switch);

        self::assertSame(42, $pool->get('private', static fn (): int => 42));
        self::assertTrue($pool->getItem('private')->isHit());
        self::assertTrue($pool->delete('private'));
        self::assertTrue($pool->clear());
        self::assertSame([], $this->exporter->getSpans());
    }

    public function testSwitchDoesNotCountSkippedOperationsOrTraceItsOwnCacheReads(): void
    {
        $calls = [];
        $switch = $this->createStub(InstrumentationSwitchInterface::class);
        $switch->method('isActive')->willReturnCallback(static function (string $integration, string $operation) use (&$calls, &$pool): bool {
            $calls[] = $integration.'.'.$operation;

            return 'get' === $operation && 1 === \count($calls) && $pool->get('flag', static fn (): bool => true);
        });
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'app', psr6: true, switch: $switch);
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $open = OpenSpan::activate($this, $span, MainSpan::contextFor($span));
        try {
            self::assertSame(42, $pool->get('private', static fn (): int => 42));
            self::assertSame(42, $pool->get('private', static fn (): int => 0));
            self::assertTrue($pool->hasItem('private'));
            self::assertTrue($pool->delete('private'));
        } finally {
            $open->end();
        }

        self::assertSame(['cache.get', 'cache.get', 'cache.has_item', 'cache.delete'], $calls);
        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertSame('private', $spans[0]->getAttributes()->get('cache.key'));
        self::assertSame(1, $spans[1]->getAttributes()->get('traceway.cache.misses'));
        self::assertSame(0, $spans[1]->getAttributes()->get('traceway.cache.hits'));
    }

    public function testPsr6OperationsAreOptionalAndRedactKeys(): void
    {
        $inner = new ArrayAdapter();
        $plain = new TraceableCachePool($inner, 'test', 'cache.app');
        self::assertFalse($plain->hasItem('private'));
        self::assertCount(0, $this->exporter->getSpans());

        $pool = new TraceableCachePool($inner, 'test', 'cache.app', psr6: true, redactKeys: true);
        $item = $pool->getItem('private');
        self::assertFalse($item->isHit());
        self::assertTrue($pool->save($item->set('value')));
        self::assertTrue($pool->hasItem('private'));
        $items = $pool->getItems(['private']);
        $items = \is_array($items) ? $items : iterator_to_array($items);
        self::assertSame('value', $items['private']->get());
        self::assertTrue($pool->saveDeferred($item));
        self::assertTrue($pool->commit());
        self::assertTrue($pool->deleteItem('private'));
        self::assertTrue($pool->deleteItems(['private']));

        $spans = $this->exporter->getSpans();
        self::assertSame([
            'cache.get_item', 'cache.save', 'cache.has_item', 'cache.get_items',
            'cache.save_deferred', 'cache.commit', 'cache.delete_item', 'cache.delete_items',
        ], array_map(static fn ($span) => $span->getName(), $spans));
        self::assertFalse($spans[0]->getAttributes()->get('cache.hit'));
        self::assertTrue($spans[2]->getAttributes()->get('cache.hit'));
        self::assertSame(1, $spans[3]->getAttributes()->get('cache.key.count'));
        foreach ([0, 1, 2, 4, 6] as $index) {
            self::assertSame('REDACTED', $spans[$index]->getAttributes()->get('cache.key'));
        }
    }

    public function testFastMissCanBypassDurationThreshold(): void
    {
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app', minDurationMs: 10000, psr6: true, redactKeys: true, missesAreSpans: true);
        self::assertFalse($pool->hasItem('secret'));
        self::assertSame('value', $pool->get('secret', static fn () => 'value'));
        self::assertTrue($pool->hasItem('secret'));
        self::assertCount(2, $this->exporter->getSpans());
        self::assertSame('REDACTED', $this->exporter->getSpans()[1]->getAttributes()->get('cache.key'));
    }

    public function testThresholdKeepsFastFailuresAndLeavesCallbackMetadataIntact(): void
    {
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app', minDurationMs: 10000, redactKeys: true);
        $failure = new \DomainException('failed to load');
        try {
            $pool->get('private', static fn () => throw $failure);
            self::fail('Expected the original loader failure.');
        } catch (\DomainException $error) {
            self::assertSame($failure, $error);
        }
        $calls = 0;
        $load = static function (ItemInterface $item, bool &$save) use (&$calls): int {
            $save = false;

            return ++$calls;
        };
        self::assertSame(1, $pool->get('private', $load, 0.0, $metadata));
        self::assertIsArray($metadata);
        self::assertSame(2, $pool->get('private', $load));

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertSame('REDACTED', $spans[0]->getAttributes()->get('cache.key'));
        self::assertNull($spans[0]->getAttributes()->get('cache.hit'));
        self::assertNull(Context::storage()->scope());
    }

    public function testReadPreservesCustomTracingAndCallbackMetadata(): void
    {
        $pool = new class(new ArrayAdapter(), 'test', 'cache.app') extends TraceableCachePool {
            protected function traced(string $spanName, array $attributes, \Closure $op, ?\Closure $outcome = null): mixed
            {
                return parent::traced('custom.'.$spanName, $attributes, $op, $outcome);
            }
        };

        $pool->get('item', static fn (): string => 'value', 0.0, $metadata);
        self::assertIsArray($metadata);
        self::assertSame('custom.cache.get', $this->exporter->getSpans()[0]->getName());
    }

    public function testGetCreatesSpanOnHit(): void
    {
        $inner = $this->createCachePool('cached-value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $result = $pool->get('my_key', static fn () => 'computed');

        self::assertSame('cached-value', $result);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('cache.get', $spans[0]->getName());
        self::assertSame(SpanKind::KIND_INTERNAL, $spans[0]->getKind());

        $attrs = $spans[0]->getAttributes()->toArray();
        self::assertSame('my_key', $attrs['cache.key']);
        self::assertSame('cache.app', $attrs['cache.pool']);
        self::assertTrue($attrs['cache.hit']);
    }

    public function testGetCreatesSpanOnMiss(): void
    {
        $inner = $this->createCachePool('computed-value', false);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $result = $pool->get('missing_key', static fn () => 'computed-value');

        self::assertSame('computed-value', $result);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);

        $attrs = $spans[0]->getAttributes()->toArray();
        self::assertFalse($attrs['cache.hit']);
    }

    public function testGetRecordsExceptionOnError(): void
    {
        $inner = $this->createFailingCachePool(new \RuntimeException('Cache backend down'));
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cache backend down');

        try {
            $pool->get('key', static fn () => 'value');
        } finally {
            $spans = $this->exporter->getSpans();
            self::assertCount(1, $spans);
            self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
            self::assertSame('Cache backend down', $spans[0]->getStatus()->getDescription());

            $events = $spans[0]->getEvents();
            self::assertNotEmpty($events);
            self::assertSame('exception', $events[0]->getName());
        }
    }

    public function testDeleteCreatesSpan(): void
    {
        $inner = $this->createCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $result = $pool->delete('old_key');

        self::assertTrue($result);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('cache.delete', $spans[0]->getName());
        self::assertSame(SpanKind::KIND_INTERNAL, $spans[0]->getKind());

        $attrs = $spans[0]->getAttributes()->toArray();
        self::assertSame('old_key', $attrs['cache.key']);
        self::assertSame('cache.app', $attrs['cache.pool']);
    }

    public function testDeleteRecordsExceptionOnError(): void
    {
        $inner = $this->createFailingCachePool(new \RuntimeException('Delete failed'));
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Delete failed');

        try {
            $pool->delete('key');
        } finally {
            $spans = $this->exporter->getSpans();
            self::assertCount(1, $spans);
            self::assertSame('cache.delete', $spans[0]->getName());
            self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
            self::assertSame('Delete failed', $spans[0]->getStatus()->getDescription());

            $events = $spans[0]->getEvents();
            self::assertNotEmpty($events);
            self::assertSame('exception', $events[0]->getName());
        }
    }

    public function testClearCreatesSpan(): void
    {
        $inner = $this->createCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $result = $pool->clear();

        self::assertTrue($result);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('cache.clear', $spans[0]->getName());
        self::assertSame(SpanKind::KIND_INTERNAL, $spans[0]->getKind());

        $attrs = $spans[0]->getAttributes()->toArray();
        self::assertSame('cache.app', $attrs['cache.pool']);
    }

    public function testClearRecordsExceptionOnError(): void
    {
        $inner = $this->createFailingCachePool(new \RuntimeException('Clear failed'));
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Clear failed');

        try {
            $pool->clear();
        } finally {
            $spans = $this->exporter->getSpans();
            self::assertCount(1, $spans);
            self::assertSame('cache.clear', $spans[0]->getName());
            self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        }
    }

    public function testPsr6MethodsDelegateWithoutTracing(): void
    {
        $inner = $this->createCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $pool->hasItem('key');
        $pool->deleteItem('key');

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testPruneDelegatesToPruneablePool(): void
    {
        $inner = new class implements AdapterInterface, CacheInterface, PruneableInterface {
            public bool $pruned = false;

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                return null;
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function getItem(mixed $key): CacheItem
            {
                throw new \LogicException('Not implemented');
            }

            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(mixed $key): bool
            {
                return false;
            }

            public function clear(string $prefix = ''): bool
            {
                return true;
            }

            public function deleteItem(string $key): bool
            {
                return true;
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(CacheItemInterface $item): bool
            {
                return true;
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }

            public function prune(): bool
            {
                $this->pruned = true;

                return true;
            }
        };

        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        self::assertTrue($pool->prune());
        self::assertTrue($inner->pruned);
        self::assertEmpty($this->exporter->getSpans());
    }

    public function testPruneReturnsFalseForNonPruneablePool(): void
    {
        $inner = $this->createCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        self::assertFalse($pool->prune());
        self::assertEmpty($this->exporter->getSpans());
    }

    public function testGetRejectsPoolWithoutCacheInterface(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must implement');

        $inner = $this->createStub(CacheItemPoolInterface::class);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');
        $pool->get('key', static fn () => 'value');
    }

    public function testDeleteRejectsPoolWithoutCacheInterface(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('must implement');

        $inner = $this->createStub(CacheItemPoolInterface::class);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');
        $pool->delete('key');
    }

    public function testPsr6DelegationMethods(): void
    {
        $inner = $this->createCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        self::assertTrue($pool->deleteItems(['a', 'b']));
        self::assertTrue($pool->commit());
        self::assertEmpty($pool->getItems(['a']));
        self::assertEmpty($this->exporter->getSpans());
    }

    public function testSaveAndSaveDeferredDelegate(): void
    {
        $inner = $this->createCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $item = $this->createStub(CacheItemInterface::class);
        self::assertTrue($pool->save($item));
        self::assertTrue($pool->saveDeferred($item));
        self::assertEmpty($this->exporter->getSpans());
    }

    public function testResetClearsTracerAndResetsPool(): void
    {
        $inner = $this->createResettableCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $pool->get('key', static fn () => 'value');
        self::assertCount(1, $this->exporter->getSpans());

        $pool->reset();

        $pool->get('key2', static fn () => 'value');
        self::assertCount(2, $this->exporter->getSpans());
    }

    public function testResetWithNonResettablePool(): void
    {
        $inner = $this->createCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');

        $pool->reset();

        $pool->get('key', static fn () => 'value');
        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testClearDelegatesToNonAdapterPool(): void
    {
        $inner = new class implements CacheItemPoolInterface, CacheInterface {
            public bool $cleared = false;

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                return null;
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function getItem(mixed $key): CacheItem
            {
                throw new \LogicException('Not implemented');
            }

            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(mixed $key): bool
            {
                return false;
            }

            public function clear(): bool
            {
                $this->cleared = true;

                return true;
            }

            public function deleteItem(string $key): bool
            {
                return true;
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(CacheItemInterface $item): bool
            {
                return true;
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }
        };

        $pool = new TraceableCachePool($inner, 'test-tracer', 'cache.app');
        $result = $pool->clear();

        self::assertTrue($result);
        self::assertTrue($inner->cleared);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('cache.clear', $spans[0]->getName());
    }

    public function testCustomTracerName(): void
    {
        $inner = $this->createCachePool('value', true);
        $pool = new TraceableCachePool($inner, 'my-app', 'cache.app');

        $pool->get('key', static fn () => 'value');

        $spans = $this->exporter->getSpans();
        self::assertSame('my-app', $spans[0]->getInstrumentationScope()->getName());
    }

    /**
     * Creates a mock that implements AdapterInterface and CacheInterface.
     */
    private function createCachePool(mixed $returnValue, bool $isHit): AdapterInterface&CacheInterface
    {
        $mock = new class($returnValue, $isHit) implements AdapterInterface, CacheInterface {
            public function __construct(
                private readonly mixed $returnValue,
                private readonly bool $isHit,
            ) {
            }

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                if ($this->isHit) {
                    return $this->returnValue;
                }

                $item = new class implements ItemInterface {
                    public function getKey(): string
                    {
                        return '';
                    }

                    public function get(): mixed
                    {
                        return null;
                    }

                    public function isHit(): bool
                    {
                        return false;
                    }

                    public function set(mixed $value): static
                    {
                        return $this;
                    }

                    public function expiresAt(?\DateTimeInterface $expiration): static
                    {
                        return $this;
                    }

                    public function expiresAfter(\DateInterval|int|null $time): static
                    {
                        return $this;
                    }

                    // Param is untyped so this mock works against both cache-contracts v2
                    // (untyped param) and v3+ (`string|iterable $tags`). PHP contravariance
                    // allows widening parameter types in subclasses; narrowing is rejected.
                    public function tag($tags): static
                    {
                        return $this;
                    }

                    public function getMetadata(): array
                    {
                        return [];
                    }
                };

                $save = true;

                return $callback($item, $save);
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function getItem(mixed $key): CacheItem
            {
                throw new \LogicException('Not implemented');
            }

            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(mixed $key): bool
            {
                return false;
            }

            public function clear(string $prefix = ''): bool
            {
                return true;
            }

            public function deleteItem(string $key): bool
            {
                return true;
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(CacheItemInterface $item): bool
            {
                return true;
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }
        };

        return $mock;
    }

    private function createResettableCachePool(mixed $returnValue, bool $isHit): AdapterInterface&CacheInterface&ResetInterface
    {
        $mock = new class($returnValue, $isHit) implements AdapterInterface, CacheInterface, ResetInterface {
            public bool $wasReset = false;

            public function __construct(
                private readonly mixed $returnValue,
                private readonly bool $isHit,
            ) {
            }

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                return $this->isHit ? $this->returnValue : $callback(
                    new class implements ItemInterface {
                        public function getKey(): string
                        {
                            return '';
                        }

                        public function get(): mixed
                        {
                            return null;
                        }

                        public function isHit(): bool
                        {
                            return false;
                        }

                        public function set(mixed $value): static
                        {
                            return $this;
                        }

                        public function expiresAt(?\DateTimeInterface $expiration): static
                        {
                            return $this;
                        }

                        public function expiresAfter(\DateInterval|int|null $time): static
                        {
                            return $this;
                        }

                        // Param is untyped so this mock works against both cache-contracts v2
                        // (untyped param) and v3+ (`string|iterable $tags`). PHP contravariance
                        // allows widening parameter types in subclasses; narrowing is rejected.
                        public function tag($tags): static
                        {
                            return $this;
                        }

                        public function getMetadata(): array
                        {
                            return [];
                        }
                    },
                    $save = true,
                );
            }

            public function delete(string $key): bool
            {
                return true;
            }

            public function getItem(mixed $key): CacheItem
            {
                throw new \LogicException('Not implemented');
            }

            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(mixed $key): bool
            {
                return false;
            }

            public function clear(string $prefix = ''): bool
            {
                return true;
            }

            public function deleteItem(string $key): bool
            {
                return true;
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(CacheItemInterface $item): bool
            {
                return true;
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }

            public function reset(): void
            {
                $this->wasReset = true;
            }
        };

        return $mock;
    }

    private function createFailingCachePool(\Throwable $exception): AdapterInterface&CacheInterface
    {
        $mock = new class($exception) implements AdapterInterface, CacheInterface {
            public function __construct(private readonly \Throwable $exception)
            {
            }

            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                throw $this->exception;
            }

            public function delete(string $key): bool
            {
                throw $this->exception;
            }

            public function getItem(mixed $key): CacheItem
            {
                throw new \LogicException('Not implemented');
            }

            public function getItems(array $keys = []): iterable
            {
                return [];
            }

            public function hasItem(mixed $key): bool
            {
                return false;
            }

            public function clear(string $prefix = ''): bool
            {
                throw $this->exception;
            }

            public function deleteItem(string $key): bool
            {
                return true;
            }

            public function deleteItems(array $keys): bool
            {
                return true;
            }

            public function save(CacheItemInterface $item): bool
            {
                return true;
            }

            public function saveDeferred(CacheItemInterface $item): bool
            {
                return true;
            }

            public function commit(): bool
            {
                return true;
            }
        };

        return $mock;
    }

    public function testResetTellsThePoolAboutTheShutdown(): void
    {
        $pool = new class extends ArrayAdapter {
            /** @var list<mixed> */
            public array $received = [];

            public function reset(): void
            {
                $this->received = \func_get_args();
            }
        };

        (new TraceableCachePool($pool, 'test', 'pool'))->reset(true);

        self::assertSame([true], $pool->received);
    }

    public function testFastOperationsAreOnlyCounted(): void
    {
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app', minDurationMs: 1000);
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('GET /')->startSpan();
        $open = OpenSpan::activate($this, $span, MainSpan::contextFor($span));
        for ($i = 0; $i < 3; ++$i) {
            $pool->get('key', static fn (): string => 'value');
        }
        $open->end();

        self::assertCount(1, $this->exporter->getSpans());
        self::assertSame(1, $this->exporter->getSpans()[0]->getAttributes()->get('traceway.cache.misses'));
        self::assertSame(2, $this->exporter->getSpans()[0]->getAttributes()->get('traceway.cache.hits'));
    }

    public function testNestedReadsKeepSeparateHitFlagsAndReleaseTheCallback(): void
    {
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app');
        $pool->get('inner', static fn (): int => 42);
        $load = static fn (): int => $pool->get('inner', static fn (): int => 0);
        $weak = \WeakReference::create($load);
        self::assertSame(42, $pool->get('outer', $load));
        unset($load);
        self::assertNull($weak->get());

        [, $inner, $outer] = $this->exporter->getSpans();
        self::assertTrue($inner->getAttributes()->get('cache.hit'));
        self::assertFalse($outer->getAttributes()->get('cache.hit'));
        self::assertSame($outer->getSpanId(), $inner->getParentSpanId());
    }

    public function testWhatAMissRunsIsBelowTheCacheSpan(): void
    {
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app');
        $tracer = Globals::tracerProvider()->getTracer('test');
        $request = $tracer->spanBuilder('GET /')->startSpan();
        $open = OpenSpan::activate($this, $request, MainSpan::contextFor($request));

        $pool->get('key', static function () use ($tracer): string {
            $tracer->spanBuilder('SELECT orders')->startSpan()->end();

            return 'value';
        });
        self::assertSame($request->getContext()->getSpanId(), Span::getCurrent()->getContext()->getSpanId(), 'The cache span is no longer active once the read is over.');
        $open->end();

        [$query, $cache] = $this->exporter->getSpans();
        self::assertSame('cache.get', $cache->getName());
        self::assertSame($cache->getSpanId(), $query->getParentSpanId(), 'The query of a miss is part of the cache read.');
        self::assertSame($request->getContext()->getSpanId(), $cache->getParentSpanId());
        self::assertFalse($cache->getAttributes()->get('cache.hit'));
    }

    public function testACallbackThatThrowsLeavesNoScopeBehind(): void
    {
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app');

        try {
            $pool->get('key', static fn () => throw new \DomainException('no value'));
            self::fail('The exception of the callback should reach the caller.');
        } catch (\DomainException) {
        }

        self::assertNull(Context::storage()->scope());
        self::assertSame(StatusCode::STATUS_ERROR, $this->exporter->getSpans()[0]->getStatus()->getCode());
    }

    public function testWithAMinimumDurationTheSpanIsCreatedOnceTheReadIsOver(): void
    {
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app', minDurationMs: 1);
        $tracer = Globals::tracerProvider()->getTracer('test');
        $request = $tracer->spanBuilder('GET /')->startSpan();
        $open = OpenSpan::activate($this, $request, MainSpan::contextFor($request));

        $pool->get('key', static function () use ($tracer): string {
            usleep(2000);
            $tracer->spanBuilder('SELECT orders')->startSpan()->end();

            return 'value';
        });
        $open->end();

        [$query, $cache] = $this->exporter->getSpans();
        self::assertSame('cache.get', $cache->getName());
        self::assertSame($request->getContext()->getSpanId(), $query->getParentSpanId(), 'Whether the read gets a span is only known afterwards, so it cannot be a parent.');
    }

    public function testPollingOutsideAUnitOfWorkIsNotTraced(): void
    {
        $pool = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app', onlyWithParent: true);
        self::assertSame('value', $pool->get('key', static fn (): string => 'value'));

        self::assertCount(0, $this->exporter->getSpans());
    }
}
