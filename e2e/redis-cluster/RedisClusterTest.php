<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Functional;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\RedisTestBundle;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class RedisClusterTest extends TestCase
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

    public function testCommandsAcrossThreePrimariesRemainPrivateAndKeepTheirParent(): void
    {
        $kernel = new OpenTelemetryTestKernel(
            ['traces' => ['redis' => ['clients' => ['test.redis.cluster']]]],
            [new RedisTestBundle('127.0.0.1:7000')]
        );
        $kernel->boot();
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        $expected = [];
        try {
            $cluster = $kernel->getContainer()->get('test.redis.cluster');
            self::assertInstanceOf(\RedisCluster::class, $cluster);
            self::assertCount(3, $cluster->_masters());

            // A direct read from each owner proves the three keys are on distinct nodes.
            foreach ([7000 => '{b}', 7001 => '{c}', 7002 => '{a}'] as $port => $tag) {
                $key = 'private-key-'.$tag;
                self::assertTrue($cluster->set($key, 'private-value'));
                self::assertSame('private-value', $cluster->get($key));
                $node = new \Redis();
                self::assertTrue($node->connect('127.0.0.1', $port, 1.0));
                self::assertSame('private-value', $node->get($key));
                $node->close();

                self::assertFalse($cluster->hGet($key, 'private-field'));
                self::assertStringStartsWith('WRONGTYPE', $cluster->getLastError());
                self::assertFalse($cluster->get($key.'-missing'));
                self::assertNull($cluster->getLastError());
                self::assertSame(1, $cluster->del($key));
                self::assertSame($parent, Span::getCurrent());
                array_push($expected, ['SET'], ['GET'], ['HGET', 'redis.error'], ['GET'], ['DEL']);
            }

            // A forbidden SCAN inside MULTI throws and must not leave its scope attached.
            $cluster->multi();
            try {
                $cursor = null;
                $cluster->hScan('private-key', $cursor);
                self::fail('Expected the native RedisCluster exception.');
            } catch (\RedisClusterException) {
                self::assertSame($parent, Span::getCurrent());
            } finally {
                $cluster->discard();
            }
            array_push($expected, ['MULTI'], ['HSCAN', \RedisClusterException::class], ['DISCARD']);
        } finally {
            $scope->detach();
            $parent->end();
            $kernel->shutdown();
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(1 + \count($expected), $spans);
        foreach ($expected as $index => $command) {
            $span = $spans[$index];
            $attributes = ['db.system.name' => 'redis', 'db.operation.name' => $command[0]];
            if (isset($command[1])) {
                $attributes['error.type'] = $command[1];
            }
            self::assertSame($command[0], $span->getName());
            self::assertSame(SpanKind::KIND_CLIENT, $span->getKind());
            self::assertSame($parent->getContext()->getTraceId(), $span->getTraceId());
            self::assertSame($parent->getContext()->getSpanId(), $span->getParentSpanId());
            self::assertSame($attributes, $span->getAttributes()->toArray());
            self::assertSame(isset($command[1]) ? StatusCode::STATUS_ERROR : StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
            self::assertSame('', $span->getStatus()->getDescription());
            self::assertCount(0, $span->getEvents());
        }
    }
}
