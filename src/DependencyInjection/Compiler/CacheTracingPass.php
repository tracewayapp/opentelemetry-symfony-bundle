<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Cache\NamespacedPoolInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
use Traceway\OpenTelemetryBundle\Cache\TraceableCachePool;
use Traceway\OpenTelemetryBundle\Cache\TraceableNamespacedCachePool;
use Traceway\OpenTelemetryBundle\Cache\TraceableNamespacedTagAwareCachePool;
use Traceway\OpenTelemetryBundle\Cache\TraceableTagAwareCachePool;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;

/**
 * Decorates all services tagged with 'cache.pool' or 'cache.taggable' with our tracing wrapper.
 *
 * Tag-aware pools get {@see TraceableTagAwareCachePool} (or
 * {@see TraceableNamespacedTagAwareCachePool} when also namespaced),
 * namespaced pools (Symfony 7.3+) get {@see TraceableNamespacedCachePool},
 * and others get {@see TraceableCachePool}. Decoration priority -32 ensures
 * we wrap after Symfony's own TraceableAdapter (profiler) at -16.
 */
final class CacheTracingPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('open_telemetry.cache_enabled')) {
            return;
        }

        if (!$container->getParameter('open_telemetry.cache_enabled')) {
            return;
        }

        $tracerName = $container->getParameter('open_telemetry.tracer_name');
        \assert(\is_string($tracerName));

        /** @var string[] $excludedPools */
        $excludedPools = $container->hasParameter('open_telemetry.cache_excluded_pools')
            ? $container->getParameter('open_telemetry.cache_excluded_pools')
            : [];

        $onlyWithParent = $container->hasParameter('open_telemetry.cache_only_with_parent') && true === $container->getParameter('open_telemetry.cache_only_with_parent');
        $minDurationMs = $container->hasParameter('open_telemetry.cache_min_duration_ms') ? $container->getParameter('open_telemetry.cache_min_duration_ms') : 0;

        // A tag-aware Redis pool carries both tags.
        $pools = $container->findTaggedServiceIds('cache.pool') + $container->findTaggedServiceIds('cache.taggable');

        foreach ($pools as $id => $tags) {
            $definition = $container->getDefinition($id);
            $firstTag = $tags[0] ?? null;
            $taggedPool = \is_array($firstTag) ? $firstTag['pool'] ?? null : null;

            // With early_expiration_message_bus, Symfony looks the pool up by its id and needs to find the very same object.
            if ($definition->hasMethodCall('setCallbackWrapper')) {
                continue;
            }

            if ($definition->isAbstract() || \in_array($id, $excludedPools, true) || \in_array($taggedPool, $excludedPools, true)) {
                continue;
            }

            // CachePoolPass (priority 32) strips `name` before us; fallback kept for custom orderings/manual tags.
            $poolName = \is_array($firstTag) && \is_string($firstTag['name'] ?? null) ? $firstTag['name'] : (\is_string($taggedPool) ? $taggedPool : $id);
            $class = $definition->getClass();
            while ($definition instanceof ChildDefinition) {
                $definition = $container->findDefinition($definition->getParent());
                $class ??= $definition->getClass();
            }

            $isTagAware = null !== $class && is_subclass_of($class, TagAwareCacheInterface::class);
            $isNamespaced = interface_exists(NamespacedPoolInterface::class)
                && null !== $class
                && is_subclass_of($class, NamespacedPoolInterface::class);

            if ($isTagAware && $isNamespaced) {
                $decoratorClass = TraceableNamespacedTagAwareCachePool::class;
            } elseif ($isTagAware) {
                $decoratorClass = TraceableTagAwareCachePool::class;
            } elseif ($isNamespaced) {
                $decoratorClass = TraceableNamespacedCachePool::class;
            } else {
                $decoratorClass = TraceableCachePool::class;
            }
            $decoratorId = $id.'.otel';
            $innerId = $decoratorId.'.inner';

            $decorator = new Definition($decoratorClass);
            $decorator->setArgument('$pool', new Reference($innerId));
            $decorator->setArgument('$tracerName', $tracerName);
            $decorator->setArgument('$poolName', $poolName);
            $decorator->setArgument('$onlyWithParent', $onlyWithParent);
            $decorator->setArgument('$minDurationMs', $minDurationMs);
            $decorator->setArgument('$switch', new Reference(InstrumentationSwitchInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
            foreach (['active' => '$active', 'psr6' => '$psr6', 'redact_keys' => '$redactKeys', 'misses_are_spans' => '$missesAreSpans'] as $option => $argument) {
                if ($container->hasParameter('open_telemetry.cache_'.$option)) {
                    $decorator->setArgument($argument, $container->getParameter('open_telemetry.cache_'.$option));
                }
            }
            $decorator->setDecoratedService($id, $innerId, -32);
            // Symfony 8.2 closes connections when it resets a pool at shutdown, which this attribute asks it to announce.
            $decorator->addTag('kernel.reset', ['method' => 'reset', 'on_shutdown' => 'flag']);

            $container->setDefinition($decoratorId, $decorator);
        }
    }
}
