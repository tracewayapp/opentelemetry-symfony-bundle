<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** @internal */
final class KernelTracingPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('open_telemetry.kernel.event_dispatcher') || !$container->hasDefinition('event_dispatcher')) {
            return;
        }

        // Symfony 8.2 compiles listeners after removing private services. Keep the
        // original dispatcher addressable so the pass can follow our decorator.
        $dispatcher = $container->getDefinition('event_dispatcher');
        if (EventDispatcher::class === $dispatcher->getClass()) {
            $dispatcher->addTag('container.do_not_inline');
        }
    }
}
