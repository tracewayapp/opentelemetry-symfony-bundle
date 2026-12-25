<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\DataCollector;

use OpenTelemetry\API\Globals;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Traceway\OpenTelemetryBundle\DataCollector\TraceDataCollector;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Util\CurrentTrace;

final class TraceDataCollectorTest extends TestCase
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

    public function testKeepsTheTraceOfTheRequest(): void
    {
        $collector = new TraceDataCollector(new CurrentTrace('https://traces.test/{traceId}'));
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('GET /')->startSpan();
        $scope = $span->activate();
        $collector->collect(new Request(), new Response());
        $scope->detach();
        $span->end();

        $stored = unserialize(serialize($collector));
        self::assertInstanceOf(TraceDataCollector::class, $stored);
        self::assertSame($span->getContext()->getTraceId(), $stored->getTraceId());
        self::assertSame('https://traces.test/'.$span->getContext()->getTraceId(), $stored->getUrl());
        self::assertTrue($stored->isSampled());
    }

    public function testARequestWithoutATrace(): void
    {
        $collector = new TraceDataCollector(new CurrentTrace(null));
        $collector->collect(new Request(), new Response());

        self::assertNull($collector->getTraceId());
        self::assertNull($collector->getUrl());
        self::assertFalse($collector->isSampled());
        self::assertSame('TracerProvider', $collector->getProvider());
    }
}
