<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\RateLimiter;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\RateLimiter\Storage\StorageInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\InternalOperation;
use Traceway\OpenTelemetryBundle\RateLimiter\TraceableStorage;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class TraceableStorageTest extends TestCase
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

    public function testStorageSharesStateWithUntracedLimitersWithoutExportingKeys(): void
    {
        $store = new InMemoryStorage();
        $options = ['id' => 'orders', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute'];
        $traced = new RateLimiterFactory($options, new TraceableStorage($store, new InternalOperation('test')));
        $plain = new RateLimiterFactory($options, $store);
        $key = 'private@example.com';

        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            self::assertTrue($traced->create($key)->consume()->isAccepted());
            self::assertFalse($plain->create($key)->consume()->isAccepted());
            self::assertFalse($traced->create($key)->consume()->isAccepted());
            $traced->create($key)->reset();
            self::assertTrue($plain->create($key)->consume()->isAccepted());
            self::assertSame($parent, Span::getCurrent());
        } finally {
            $scope->detach();
            $parent->end();
        }

        $names = [];
        foreach ($this->exporter->getSpans() as $span) {
            if ('request' === $span->getName()) {
                continue;
            }
            $names[] = $span->getName();
            self::assertSame($parent->getContext()->getSpanId(), $span->getParentSpanId());
            self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
            self::assertSame([], $span->getAttributes()->toArray());
            self::assertSame([], $span->getEvents());
        }
        self::assertSame([
            'rate_limiter.storage.fetch',
            'rate_limiter.storage.save',
            'rate_limiter.storage.fetch',
            'rate_limiter.storage.delete',
        ], $names);
    }

    public function testStorageFailuresReachTheCallerWithoutRecordingTheKey(): void
    {
        $key = 'private@example.com';
        $failure = new \RuntimeException('Missing record for '.$key);
        $store = $this->createMock(StorageInterface::class);
        $store->expects(self::once())->method('fetch')->with($key)->willThrowException($failure);
        $storage = new TraceableStorage($store, new InternalOperation('test'));

        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            $storage->fetch($key);
            self::fail('The storage failure was swallowed.');
        } catch (\RuntimeException $caught) {
            self::assertSame($failure, $caught);
            self::assertSame($parent, Span::getCurrent());
        } finally {
            $scope->detach();
            $parent->end();
        }

        $span = $this->exporter->getSpans()[0];
        self::assertSame('rate_limiter.storage.fetch', $span->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('', $span->getStatus()->getDescription());
        self::assertSame(['error.type' => \RuntimeException::class], $span->getAttributes()->toArray());
        self::assertSame([], $span->getEvents());
    }
}
