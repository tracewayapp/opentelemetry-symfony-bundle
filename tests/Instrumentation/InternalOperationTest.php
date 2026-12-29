<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Instrumentation;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeys;
use OpenTelemetry\Context\ScopeInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\InternalOperation;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class InternalOperationTest extends TestCase
{
    use OTelTestTrait;

    private SpanInterface $parent;
    private ScopeInterface $scope;

    protected function setUp(): void
    {
        $this->setUpOTel();
        Health::configure('test');
        $this->parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $this->scope = $this->parent->activate();
    }

    protected function tearDown(): void
    {
        $this->scope->detach();
        $this->parent->end();
        Health::configure(null);
        $this->tearDownOTel();
    }

    public function testFailedTracerLookupExecutesTheOperationOnceAndAllowsRecovery(): void
    {
        $provider = $this->createStub(TracerProviderInterface::class);
        $provider->method('getTracer')->willThrowException(new \RuntimeException('SDK unavailable'));
        $trace = new InternalOperation('test');
        $attempts = 0;
        $scope = Configurator::create()->withTracerProvider($provider)->activate();
        try {
            $result = $trace->run('notifier.send', static function () use (&$attempts): int {
                return ++$attempts;
            });
            self::assertSame(1, $result);
            self::assertSame(1, $attempts);
            self::assertSame($this->parent, Span::getCurrent());
        } finally {
            $scope->detach();
        }

        self::assertTrue($trace->run('rate_limiter.consume', static fn (): bool => true));
        self::assertCount(1, $this->exporter->getSpans());
        self::assertSame('rate_limiter.consume', $this->exporter->getSpans()[0]->getName());
        self::assertSame(['instrumentation.start.failure' => 1], $this->failures());
    }

    public function testEndingASpanCannotReplaceTheResultOrLeaveTheChildActive(): void
    {
        $child = $this->createMock(SpanInterface::class);
        $child->expects(self::once())->method('end')->willThrowException(new \RuntimeException('Export failed'));
        $scope = $this->useChildSpan($child);
        try {
            $result = (new InternalOperation('test'))->run('rate_limiter.consume', static fn (): SpanInterface => Span::getCurrent());
            self::assertSame($child, $result);
            self::assertSame($this->parent, Span::getCurrent());
        } finally {
            $scope->detach();
        }

        self::assertSame(['instrumentation.end.failure' => 1], $this->failures());
    }

    public function testBrokenErrorReportingAndExportPreserveTheOriginalFailure(): void
    {
        $failure = new \DomainException('Delivery failed for private@example.com');
        $child = $this->createMock(SpanInterface::class);
        $child->expects(self::once())->method('setAttribute')->with('error.type', \DomainException::class)
            ->willThrowException(new \RuntimeException('Cannot attach attributes'));
        $child->expects(self::once())->method('end')->willThrowException(new \RuntimeException('Export failed'));
        $scope = $this->useChildSpan($child);
        try {
            (new InternalOperation('test'))->run('notifier.send', static fn () => throw $failure);
            self::fail('The original operation failure was swallowed.');
        } catch (\DomainException $caught) {
            self::assertSame($failure, $caught);
            self::assertSame($this->parent, Span::getCurrent());
        } finally {
            $scope->detach();
        }

        self::assertSame(['instrumentation.attributes.failure' => 1, 'instrumentation.end.failure' => 1], $this->failures());
    }

    public function testOnlyAFiberWithAnAttachedContextCreatesAChildSpan(): void
    {
        $trace = new InternalOperation('test');
        $operation = static fn (): int => $trace->run('rate_limiter.consume', static fn (): int => 42);
        $unbound = new \Fiber($operation);
        $unbound->start();
        self::assertSame(42, $unbound->getReturn());
        self::assertSame([], $this->exporter->getSpans());

        $bound = new \Fiber(FiberContext::wrap($operation));
        $bound->start();
        self::assertSame(42, $bound->getReturn());
        self::assertCount(1, $this->exporter->getSpans());
        self::assertSame($this->parent->getContext()->getSpanId(), $this->exporter->getSpans()[0]->getParentSpanId());
        self::assertSame($this->parent, Span::getCurrent());
    }

    private function useChildSpan(SpanInterface&MockObject $child): ScopeInterface
    {
        $child->method('storeInContext')->willReturnCallback(static fn (ContextInterface $context): ContextInterface => $context->with(ContextKeys::span(), $child));
        $builder = $this->createStub(SpanBuilderInterface::class);
        $builder->method('setParent')->willReturnSelf();
        $builder->method('setAttributes')->willReturnSelf();
        $builder->method('startSpan')->willReturn($child);
        $tracer = $this->createStub(TracerInterface::class);
        $tracer->method('isEnabled')->willReturn(true);
        $tracer->method('spanBuilder')->willReturn($builder);
        $provider = $this->createStub(TracerProviderInterface::class);
        $provider->method('getTracer')->willReturn($tracer);

        return Configurator::create()->withTracerProvider($provider)->activate();
    }

    /** @return array<string, int> */
    private function failures(): array
    {
        $failures = [];
        foreach ($this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints as $point) {
            $failures[$point->attributes->get('traceway.reason')] = $point->value;
        }
        ksort($failures);

        return $failures;
    }
}
