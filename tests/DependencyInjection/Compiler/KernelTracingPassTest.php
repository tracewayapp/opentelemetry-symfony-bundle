<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\KernelTracingPass;
use Traceway\OpenTelemetryBundle\EventDispatcher\TraceableEventDispatcher;

final class KernelTracingPassTest extends TestCase
{
    public function testOnlyTheDecoratedSymfonyDispatcherIsKeptForListenerCompilation(): void
    {
        $container = new ContainerBuilder();
        $pass = new KernelTracingPass();
        $original = $container->register('event_dispatcher', EventDispatcher::class);
        $pass->process($container);
        self::assertFalse($original->hasTag('container.do_not_inline'));

        $container->register('open_telemetry.kernel.event_dispatcher', TraceableEventDispatcher::class);
        $pass->process($container);
        self::assertTrue($original->hasTag('container.do_not_inline'));

        $custom = $container->register('event_dispatcher', \stdClass::class);
        $pass->process($container);
        self::assertFalse($custom->hasTag('container.do_not_inline'));
    }
}
