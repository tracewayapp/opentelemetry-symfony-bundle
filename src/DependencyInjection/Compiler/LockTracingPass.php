<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Lock\LockFactory;
use Traceway\OpenTelemetryBundle\Lock\TraceableLockFactory;

/** @internal */
final class LockTracingPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('open_telemetry.traces.lock.enabled') || !$container->getParameter('open_telemetry.traces.lock.enabled')) {
            return;
        }

        // Symfony derives all configured factories from this definition, including named stores.
        if (!$container->hasDefinition('lock.factory.abstract')) {
            return;
        }
        $factory = $container->getDefinition('lock.factory.abstract');
        if (LockFactory::class === $factory->getClass()) {
            $factory->setClass(TraceableLockFactory::class)->setArgument(1, '%open_telemetry.tracer_name%');
        }
    }
}
