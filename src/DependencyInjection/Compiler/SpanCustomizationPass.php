<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Traceway\OpenTelemetryBundle\EventSubscriber\ConsoleSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanCustomization;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;

/** @internal Skip two empty tagged iterators per request, message or command. */
final class SpanCustomizationPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        $id = 'open_telemetry.customization';
        if (!$container->hasDefinition($id)) {
            return;
        }

        $definition = $container->getDefinition($id);
        if (SpanCustomization::class !== $definition->getClass() || null !== $definition->getFactory()) {
            return;
        }

        // Run after Symfony has resolved the tagged iterators, including autoconfigured services.
        $arguments = $definition->getArguments();
        if (2 !== \count($arguments)) {
            return;
        }
        foreach ($arguments as $argument) {
            if (!$argument instanceof TaggedIteratorArgument || [] !== $argument->getValues()) {
                return;
            }
        }

        foreach ([
            'http_server.subscriber' => OpenTelemetrySubscriber::class,
            'console.subscriber' => ConsoleSubscriber::class,
            'messenger.middleware' => OpenTelemetryMiddleware::class,
        ] as $name => $class) {
            if (!$container->hasDefinition('open_telemetry.'.$name)) {
                continue;
            }
            $subscriber = $container->getDefinition('open_telemetry.'.$name);
            if ($class !== $subscriber->getClass() || null !== $subscriber->getFactory()) {
                continue;
            }
            foreach ($subscriber->getArguments() as $index => $argument) {
                if ($argument instanceof Reference && $id === (string) $argument) {
                    $subscriber->setArgument($index, null);
                }
            }
        }
    }
}
