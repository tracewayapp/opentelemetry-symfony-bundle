<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests;

use OpenTelemetry\Context\Context;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Traceway\OpenTelemetryBundle\Cache\TraceableCachePool;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbTracingOptions;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\StatementTracer;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\HttpClient\MeteredHttpClient;
use Traceway\OpenTelemetryBundle\HttpClient\ResendCountingHttpClient;
use Traceway\OpenTelemetryBundle\HttpClient\TraceableHttpClient;
use Traceway\OpenTelemetryBundle\Tracing;
use Traceway\OpenTelemetryBundle\Twig\OpenTelemetryTwigExtension;

final class FiberContextTest extends TestCase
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

    public function testWrappingCarriesTheCreatingSpanAcrossSuspensionAndFailure(): void
    {
        $tracing = new Tracing();
        $query = new StatementTracer(new DbTracingOptions('test', false), 'sqlite', null, null, null);
        $fiber = $tracing->trace('parent', static fn () => new \Fiber(FiberContext::wrap(static function (int $arg) use ($tracing, $query): void {
            self::assertTrue($query->shouldTrace());
            $tracing->trace('child', static function () use ($arg): void {
                \Fiber::suspend($arg);

                throw new \DomainException('failure');
            });
        })));

        self::assertSame(42, $fiber->start(42));
        self::assertNull(Context::storage()->scope());
        try {
            $fiber->resume();
            self::fail('Expected the application exception.');
        } catch (\DomainException $failure) {
            self::assertSame('failure', $failure->getMessage());
        }

        [$parent, $child] = $this->exporter->getSpans();
        self::assertSame($parent->getSpanId(), $child->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }

    public function testUnboundFiberDoesNotBorrowTheMainContextOrAbortTheOperation(): void
    {
        $tracing = new Tracing();
        $query = new StatementTracer(new DbTracingOptions('test', false), 'sqlite', null, null, null);
        $fiber = new \Fiber(static function () use ($tracing, $query): int {
            self::assertFalse($query->shouldTrace());
            self::assertNull((new OpenTelemetryTwigExtension())->startTemplate('page'));
            $pool = new TraceableCachePool(new ArrayAdapter(), 'fiber', 'app');
            self::assertSame(12, $pool->get('item', static fn (): int => 12));
            $response = new MockResponse('ok');
            $client = new ResendCountingHttpClient(new MeteredHttpClient(new TraceableHttpClient(new MockHttpClient($response))));
            self::assertSame('ok', $client->request('GET', 'https://example.org')->getContent());
            self::assertArrayNotHasKey('traceparent', $response->getRequestOptions()['normalized_headers']);
            self::assertTrue(FiberContext::isUnbound());
            $wrapped = new \Fiber(FiberContext::wrap(static fn () => Context::getCurrent()));
            $wrapped->start();
            self::assertSame(Context::getRoot(), $wrapped->getReturn());

            return $tracing->trace('unrelated', static fn (): int => 42);
        });
        set_error_handler(static fn (int $level, string $message) => throw new \ErrorException($message, 0, $level));
        try {
            $tracing->trace('main', static fn () => $fiber->start());
        } finally {
            restore_error_handler();
        }

        self::assertSame(42, $fiber->getReturn());
        self::assertCount(1, $this->exporter->getSpans());
        self::assertNull(Context::storage()->scope());
    }
}
