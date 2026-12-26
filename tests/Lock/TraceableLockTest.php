<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Lock;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\InMemoryStore;
use Traceway\OpenTelemetryBundle\Lock\TraceableLock;
use Traceway\OpenTelemetryBundle\Lock\TraceableLockFactory;
use Traceway\OpenTelemetryBundle\Tests\Functional\OpenTelemetryTestKernel;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class TraceableLockTest extends TestCase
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

    public function testCompiledFactoryIsOptIn(): void
    {
        foreach ([false, true] as $enabled) {
            $kernel = new OpenTelemetryTestKernel(['traces' => ['lock' => $enabled]], [], ['lock' => 'flock']);
            try {
                $kernel->boot();
                $factory = $kernel->getContainer()->get('test.lock_factory');
                self::assertSame($enabled, $factory instanceof TraceableLockFactory);
            } finally {
                $kernel->shutdown();
            }
        }
    }

    public function testContentionAndSharedAcquisitionKeepTheResourcePrivate(): void
    {
        $factory = new TraceableLockFactory(new InMemoryStore(), 'test');
        $lock = $factory->createLock('customer-secret');
        $other = $factory->createLockFromKey(new Key('customer-secret'));
        self::assertTrue($lock->acquire());
        self::assertCount(0, $this->exporter->getSpans());

        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            self::assertFalse($other->acquire());
            $lock->release();
            self::assertTrue($other->acquireRead(true));
            self::assertTrue($other->isAcquired());
            $other->refresh(10.0);
            self::assertFalse($other->isExpired());
            self::assertNull($other->getRemainingLifetime());
            $other->release();
        } finally {
            $scope->detach();
            $parent->end();
        }
        $spans = $this->exporter->getSpans();
        self::assertCount(3, $spans);
        self::assertSame('lock.acquire', $spans[0]->getName());
        self::assertSame(StatusCode::STATUS_UNSET, $spans[0]->getStatus()->getCode());
        self::assertSame(['traceway.lock.mode' => 'write', 'traceway.lock.blocking' => false, 'traceway.lock.acquired' => false], $spans[0]->getAttributes()->toArray());
        self::assertSame(['traceway.lock.mode' => 'read', 'traceway.lock.blocking' => true, 'traceway.lock.acquired' => true], $spans[1]->getAttributes()->toArray());
    }

    public function testExceptionIsRethrownWithoutExposingTheKey(): void
    {
        $inner = $this->createStub(SharedLockInterface::class);
        $failure = new \RuntimeException('private resource');
        $inner->method('acquire')->willThrowException($failure);
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            (new TraceableLock($inner, 'test'))->acquire();
            self::fail('Expected lock failure');
        } catch (\RuntimeException $e) {
            self::assertSame($failure, $e);
        } finally {
            $scope->detach();
            $parent->end();
        }
        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('', $span->getStatus()->getDescription());
        self::assertSame(\RuntimeException::class, $span->getAttributes()->get('error.type'));
        self::assertCount(0, $span->getEvents());
    }
}
