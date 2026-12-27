<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Predis\Client;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Traceway\OpenTelemetryBundle\Redis\NativeRedisHooks;
use Traceway\OpenTelemetryBundle\Redis\RedisTelemetry;
use Traceway\OpenTelemetryBundle\Redis\TraceablePredisClient;

/** @internal Only instrument identifiable service definitions. Never instantiate a client to discover its type. */
final class RedisTracingPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('open_telemetry.traces.redis.enabled') || !$container->getParameter('open_telemetry.traces.redis.enabled')) {
            return;
        }

        $predis = class_exists(Client::class) && !NativeRedisHooks::managedByContrib();
        $native = NativeRedisHooks::available();
        if (!$predis && !$native) {
            return;
        }

        /** @var list<string> $clients */
        $clients = $container->getParameter('open_telemetry.traces.redis.clients');
        $selected = [];
        foreach ($clients as $id) {
            if ($container->has($id)) {
                $selected[spl_object_id($container->findDefinition($id))] = true;
            }
        }

        $telemetry = new Reference('open_telemetry.redis.telemetry');
        $enabled = false;
        $hooks = false;
        foreach ($container->getDefinitions() as $definition) {
            if ($definition->isAbstract() || $definition->isSynthetic() || ([] !== $clients && !isset($selected[spl_object_id($definition)]))) {
                continue;
            }

            $class = $definition->getClass();
            if ($predis && Client::class === $class && null === $definition->getFactory()) {
                $definition->setClass(TraceablePredisClient::class)
                    ->addMethodCall('setTracewayTelemetry', [$telemetry]);
                $enabled = true;
            } elseif ($native && ('Redis' === $class || 'RedisCluster' === $class) && null === $definition->getConfigurator()) {
                $definition->setConfigurator([new Reference('open_telemetry.redis.hooks'), 'configure'])
                    ->addTag('open_telemetry.redis.native');
                $enabled = $hooks = true;
            }
        }

        if ($enabled) {
            $container->register((string) $telemetry, RedisTelemetry::class)
                ->setArguments(['%open_telemetry.tracer_name%'])
                ->addTag('kernel.reset', ['method' => 'reset']);
        }
        if ($hooks) {
            $container->register('open_telemetry.redis.hooks', NativeRedisHooks::class)
                ->setArguments([$telemetry])
                ->addTag('kernel.reset', ['method' => 'reset']);
        }
    }
}
