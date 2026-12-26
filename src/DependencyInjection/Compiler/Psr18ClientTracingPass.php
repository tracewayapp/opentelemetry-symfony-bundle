<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Psr\Http\Client\ClientInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\Attribute\Required;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Bundle\HttpClientInstrumentationCheck;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\InstrumentedPsr18Client;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\RequestMeter;

/**
 * Decorates PSR-18 client services with {@see InstrumentedPsr18Client}.
 *
 * Only a service whose class implements nothing beyond ClientInterface and
 * ResetInterface is decorated: the decorator replaces the service, so any other
 * interface (Symfony's Psr18Client is also a PSR-17 factory, Guzzle is
 * GuzzleHttp\ClientInterface, php-http adapters are HTTPlug clients) would
 * disappear from it and break consumers. Those multi-interface clients wrap a
 * transport that is traced already: Symfony HttpClient, or Guzzle through
 * {@see GuzzleClientTracingPass}.
 */
final class Psr18ClientTracingPass implements CompilerPassInterface
{
    use ExcludedClientServicesTrait;

    public const REQUEST_METER_ID = 'open_telemetry.http_client.request_meter';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('open_telemetry.http_client.psr18_enabled')
            || true !== $container->getParameter('open_telemetry.http_client.psr18_enabled')) {
            return;
        }

        $tracerName = $container->getParameter('open_telemetry.tracer_name');
        \assert(\is_string($tracerName));

        /** @var string[] $excludedHosts */
        $excludedHosts = $container->hasParameter('open_telemetry.http_client_excluded_hosts')
            ? $container->getParameter('open_telemetry.http_client_excluded_hosts')
            : [];

        $clients = [];
        $excluded = self::excludedServices($container);
        foreach ($container->getDefinitions() as $id => $definition) {
            if (!\in_array($id, $excluded, true) && null !== $class = $this->decoratableClass($container, $definition)) {
                $clients[$id] = $class;
            }
        }
        $skipped = self::requestedByClass($container, $clients);

        $meter = null;
        $instrumented = [];
        foreach (array_keys(array_diff_key($clients, $skipped)) as $id) {
            $meter ??= self::meterReference($container);

            $decoratorId = $id.'.otel';
            $innerId = $decoratorId.'.inner';

            $decorator = new Definition(InstrumentedPsr18Client::class);
            $decorator->setArgument('$client', new Reference($innerId));
            $decorator->setArgument('$tracerName', $tracerName);
            $decorator->setArgument('$excludedHosts', $excludedHosts);
            self::applyClientOptions($container, $decorator);
            $decorator->setArgument('$meter', $meter);
            $decorator->setDecoratedService($id, $innerId, -16);
            $decorator->addTag('kernel.reset', ['method' => 'reset']);

            $container->setDefinition($decoratorId, $decorator);
            $instrumented[] = $id;
        }

        $container->setParameter(HttpClientInstrumentationCheck::PARAMETER_PREFIX.'psr18', $instrumented);
        $container->setParameter(HttpClientInstrumentationCheck::SKIPPED_PSR18_PARAMETER, $skipped);
    }

    /** The class of a service the decorator can stand in for, null for any other service. */
    private function decoratableClass(ContainerBuilder $container, Definition $definition): ?string
    {
        if ($definition->isAbstract() || $definition->isSynthetic() || null !== $definition->getDecoratedService()) {
            return null;
        }

        $class = self::classOf($container, $definition);
        if (null === $class || InstrumentedPsr18Client::class === $class) {
            return null;
        }

        $interfaces = self::interfacesOf($class);
        if (null === $interfaces || !\in_array(ClientInterface::class, $interfaces, true)) {
            return null;
        }

        return [] === array_diff($interfaces, self::DECORATOR_INTERFACES) ? $class : null;
    }

    /**
     * The decorator replaces the service, so a service that asks for the client by its class would fail with a TypeError.
     *
     * @param array<string, string> $clients service id => class
     *
     * @return array<string, string> service id => the service that asks for it by class
     */
    private static function requestedByClass(ContainerBuilder $container, array $clients): array
    {
        // A service declared as the interface can only be asked for as what the decorator is too.
        $clients = array_filter($clients, static fn (string $class): bool => !interface_exists($class));
        if ([] === $clients) {
            return [];
        }

        $requested = [];
        foreach ($container->getDefinitions() as $consumerId => $definition) {
            foreach (self::injectedTypes($container, $definition) as $type) {
                foreach ($clients as $id => $class) {
                    if (!isset($requested[$id]) && self::accepts($type, $class) && !self::accepts($type, InstrumentedPsr18Client::class)) {
                        $requested[$id] = $consumerId;
                    }
                }
            }
        }

        return $requested;
    }

    /**
     * @return list<\ReflectionType> declared types of what the container passes to the service
     */
    private static function injectedTypes(ContainerBuilder $container, Definition $definition): array
    {
        // Loading the class of a definition nothing instantiates would report deprecations the application does not cause.
        if ($definition->isAbstract() || $definition->isSynthetic()) {
            return [];
        }

        $types = [];
        try {
            $class = self::classOf($container, $definition);
            if (null === $class || !class_exists($class)) {
                return [];
            }
            $reflection = new \ReflectionClass($class);

            $factory = $definition->getFactory();
            $methods = match (true) {
                null === $factory => [$reflection->getConstructor()],
                \is_array($factory) && \is_string($factory[0]) && \is_string($factory[1] ?? null) && method_exists($factory[0], $factory[1]) => [new \ReflectionMethod($factory[0], $factory[1])],
                default => [],
            };

            $called = [];
            foreach ($definition->getMethodCalls() as $call) {
                if (\is_array($call) && \is_string($call[0] ?? null)) {
                    $called[] = strtolower($call[0]);
                }
            }
            $isController = $definition->hasTag('controller.service_arguments');
            foreach ($reflection->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (!$method->isConstructor() && ($isController || \in_array(strtolower($method->getName()), $called, true) || [] !== $method->getAttributes(Required::class))) {
                    $methods[] = $method;
                }
            }

            foreach (array_filter($methods) as $method) {
                foreach ($method->getParameters() as $parameter) {
                    if (null !== $type = $parameter->getType()) {
                        $types[] = $type;
                    }
                }
            }
        } catch (\Throwable) {
            // A class that cannot be loaded asks for nothing.
        }

        return $types;
    }

    private static function accepts(\ReflectionType $type, string $class): bool
    {
        if ($type instanceof \ReflectionNamedType) {
            return $type->isBuiltin() ? \in_array($type->getName(), ['object', 'mixed'], true) : is_a($class, $type->getName(), true);
        }

        if ($type instanceof \ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if (self::accepts($member, $class)) {
                    return true;
                }
            }

            return false;
        }

        if ($type instanceof \ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if (!self::accepts($member, $class)) {
                    return false;
                }
            }

            return true;
        }

        return false;
    }

    private static function classOf(ContainerBuilder $container, Definition $definition): ?string
    {
        $class = $definition->getClass();
        // A child definition takes its class from its parent, which is resolved after this pass.
        for ($parent = $definition; null === $class && $parent instanceof ChildDefinition && $container->hasDefinition($parent->getParent()); $class = $parent->getClass()) {
            $parent = $container->getDefinition($parent->getParent());
        }
        if (null === $class) {
            return null;
        }

        $class = $container->getParameterBag()->resolveValue($class);

        return \is_string($class) ? ltrim($class, '\\') : null;
    }

    private const DECORATOR_INTERFACES = [ClientInterface::class, ResetInterface::class];

    /**
     * Autoloading a service class can throw when one of its own dependencies is
     * not installed (an optional normalizer, a missing interface); such a class
     * cannot be a client we need to decorate.
     *
     * @return list<string>|null
     */
    private static function interfacesOf(string $class): ?array
    {
        try {
            if (interface_exists($class)) {
                return [$class, ...array_values(class_implements($class) ?: [])];
            }

            return class_exists($class) ? array_values(class_implements($class) ?: []) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function meterReference(ContainerBuilder $container): ?Reference
    {
        if (true !== ($container->hasParameter('open_telemetry.http_client_metrics_enabled') ? $container->getParameter('open_telemetry.http_client_metrics_enabled') : false)) {
            return null;
        }

        if (!$container->hasDefinition(self::REQUEST_METER_ID)) {
            $meter = new Definition(RequestMeter::class);
            $meter->setArgument('$meterName', $container->hasParameter('open_telemetry.metrics_meter_name') ? $container->getParameter('open_telemetry.metrics_meter_name') : 'opentelemetry-symfony');
            $meter->setArgument('$excludedHosts', $container->hasParameter('open_telemetry.http_client_metrics_excluded_hosts') ? $container->getParameter('open_telemetry.http_client_metrics_excluded_hosts') : []);
            $meter->addTag('kernel.reset', ['method' => 'reset']);
            $container->setDefinition(self::REQUEST_METER_ID, $meter);
            $container->setAlias(RequestMeter::class, self::REQUEST_METER_ID);
        }

        return new Reference(self::REQUEST_METER_ID);
    }
}
