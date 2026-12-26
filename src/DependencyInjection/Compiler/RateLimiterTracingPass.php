<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Traceway\OpenTelemetryBundle\RateLimiter\TraceableRateLimiterFactory;
use Traceway\OpenTelemetryBundle\RateLimiter\TraceableStorage;

/** @internal */
final class RateLimiterTracingPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('open_telemetry.traces.rate_limiter.enabled') || !$container->getParameter('open_telemetry.traces.rate_limiter.enabled')) {
            return;
        }

        $trace = new Reference('open_telemetry.internal_operation');
        $factories = [];
        if (interface_exists(RateLimiterFactoryInterface::class)) {
            // Keep the original IDs for concrete type hints and Symfony's compound sub-limiters.
            // #[Target] and argument-name autowiring can both refer to the same factory.
            foreach ($container->getAliases() as $name => $alias) {
                $id = (string) $alias;
                if (!str_starts_with(ltrim($name, '.'), RateLimiterFactoryInterface::class.' $') || !str_starts_with($id, 'limiter.') || !$container->hasDefinition($id)) {
                    continue;
                }

                if (!isset($factories[$id])) {
                    $factories[$id] = 'open_telemetry.rate_limiter.'.$id;
                    $wrapper = $container->register($factories[$id], TraceableRateLimiterFactory::class)
                        ->setArguments([new Reference($id), $trace]);

                    // The controller #[RateLimit] listener uses a tagged locator.
                    $factory = $container->getDefinition($id);
                    if ($factory->hasTag('rate_limiter')) {
                        $wrapper->setTags(['rate_limiter' => $factory->getTag('rate_limiter')]);
                        $factory->clearTag('rate_limiter');
                    }
                }
                $container->setAlias($name, $factories[$id])->setPublic($alias->isPublic());
            }
        }

        // Symfony 6.4 through 7.2 expose only the final factory. Wrap its storage argument
        // without changing the shared storage service or replacing the concrete factory.
        foreach ($container->getDefinitions() as $id => $definition) {
            if (isset($factories[$id]) || !$definition instanceof ChildDefinition || 'limiter' !== $definition->getParent()) {
                continue;
            }

            try {
                $storage = $definition->getArgument(1);
            } catch (\OutOfBoundsException) {
                continue;
            }
            if (!$storage instanceof Reference) {
                continue;
            }

            $storageId = 'open_telemetry.rate_limiter.storage.'.$id;
            $container->register($storageId, TraceableStorage::class)->setArguments([$storage, $trace]);
            $definition->replaceArgument(1, new Reference($storageId));
        }
    }
}
