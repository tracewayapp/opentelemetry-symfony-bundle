<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Instrumentation;

use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;

final class TracerAwareTraitTest extends TestCase
{
    use TracerAwareTrait;

    private string $tracerName = 'test';

    public function testResetReusesTheSdkScopeOnlyForTheSameProvider(): void
    {
        $provider = new TracerProvider();
        $scope = Configurator::create()->withTracerProvider($provider)->activate();
        try {
            $first = $this->getTracer();
            $this->resetTracer();
            self::assertSame($first, $this->getTracer());
        } finally {
            $scope->detach();
        }

        $next = Configurator::create()->withTracerProvider(new TracerProvider())->activate();
        try {
            $this->resetTracer();
            self::assertNotSame($first, $this->getTracer());
        } finally {
            $next->detach();
        }
    }

    public function testResetReleasesTheProviderAndItsInstrumentationScope(): void
    {
        $provider = new TracerProvider();
        $scope = Configurator::create()->withTracerProvider($provider)->activate();
        try {
            $weak = \WeakReference::create($provider);
            $tracer = \WeakReference::create($this->getTracer());
            $this->resetTracer();
        } finally {
            $scope->detach();
        }

        unset($scope, $provider);
        gc_collect_cycles();
        self::assertNull($weak->get());
        self::assertNull($tracer->get());
    }

    public function testCustomProvidersCanChangeTheirTracerAtReset(): void
    {
        $provider = $this->createMock(TracerProviderInterface::class);
        $first = $this->createStub(TracerInterface::class);
        $first->method('isEnabled')->willReturn(true);
        $second = $this->createStub(TracerInterface::class);
        $provider->expects(self::exactly(2))->method('getTracer')->willReturn($first, $second);
        $scope = Configurator::create()->withTracerProvider($provider)->activate();
        try {
            self::assertSame($first, $this->getTracer());
            $this->resetTracer();
            self::assertSame($second, $this->getTracer());
        } finally {
            $scope->detach();
        }
    }
}
