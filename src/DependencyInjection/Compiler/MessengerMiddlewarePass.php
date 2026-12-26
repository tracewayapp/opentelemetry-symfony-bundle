<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Traceway\OpenTelemetryBundle\Ai\ContentMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\FailureSenderLocator;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMetricsMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;

/**
 * Adds Traceway middleware to the normalized Messenger middleware parameter of the default bus,
 * and of every bus when the matching all_buses option is on.
 *
 * FrameworkBundle creates the "<bus id>.middleware" parameter before compiler
 * passes run, and MessengerPass consumes it later in the same phase. Mutating
 * the parameter here avoids framework config list-merge semantics.
 */
final class MessengerMiddlewarePass implements CompilerPassInterface
{
    /** Service id => the pre-4.1 class-name id an application may still list in its bus config. */
    private const OPENTELEMETRY_MIDDLEWARE_IDS = [
        'open_telemetry.ai.content_middleware' => ContentMiddleware::class,
        'open_telemetry.messenger.middleware' => OpenTelemetryMiddleware::class,
        'open_telemetry.messenger.metrics_middleware' => OpenTelemetryMetricsMiddleware::class,
    ];

    /** Service id => parameter holding its all_buses option. */
    private const ALL_BUSES_PARAMETERS = [
        'open_telemetry.ai.content_middleware' => 'open_telemetry.ai.all_buses',
        'open_telemetry.messenger.middleware' => 'open_telemetry.traces.messenger.all_buses',
        'open_telemetry.messenger.metrics_middleware' => 'open_telemetry.metrics.messenger.all_buses',
    ];

    private const DISPATCH_CONTEXT_ID = 'open_telemetry.messenger.dispatch_context_middleware';

    /** FrameworkBundle's own middleware ahead of the application's, up to Symfony 8.2. */
    private const LEADING_MIDDLEWARE_IDS = [
        'add_default_stamps_middleware',
        'add_bus_name_stamp_middleware',
        'reject_redelivered_message_middleware',
        'decode_failed_message_middleware',
        'flow_context',
        'dispatch_on_failure',
        'dispatch_after_current_bus',
        'failed_message_processing_middleware',
        'deduplicate_middleware',
    ];

    private const TERMINAL_MIDDLEWARE_IDS = [
        'send_message',
        'messenger.middleware.send_message',
        'handle_message',
        'messenger.middleware.handle_message',
    ];

    public function process(ContainerBuilder $container): void
    {
        $this->observeFailureSenders($container);

        /** @var array<string, list<string>> $middlewareByBus */
        $middlewareByBus = [];

        foreach (self::ALL_BUSES_PARAMETERS as $serviceId => $allBusesParameter) {
            if (!$container->has($serviceId)) {
                continue;
            }

            foreach ($this->targetBusIds($container, $allBusesParameter) as $busId) {
                $middlewareByBus[$busId][] = $serviceId;
            }
        }

        foreach ($middlewareByBus as $busId => $serviceIds) {
            $this->insert($container, $busId.'.middleware', $serviceIds);
        }

        // Also for a bus whose configuration lists the tracing middleware by hand.
        foreach (array_keys($middlewareByBus + $container->findTaggedServiceIds('messenger.bus')) as $busId) {
            $this->insertDispatchContext($container, $busId.'.middleware');
        }
    }

    private function observeFailureSenders(ContainerBuilder $container): void
    {
        $listenerId = 'messenger.failure.send_failed_message_to_failure_transport_listener';
        if (!$container->hasDefinition('open_telemetry.messenger.worker_metrics') || !$container->hasDefinition($listenerId)) {
            return;
        }

        // A failed event can result in a retry, a rejection or a send that throws.
        // Observe only the sender Symfony uses to forward the final failure.
        $listener = $container->getDefinition($listenerId);
        $locator = $listener->getArguments()[0] ?? null;
        if (SendFailedMessageToFailureTransportListener::class === $listener->getClass() && $locator instanceof Reference) {
            $listener->replaceArgument(0, new Definition(FailureSenderLocator::class, [$locator, new Reference('open_telemetry.messenger.worker_metrics')]));
        }
    }

    /**
     * @return list<string>
     */
    private function targetBusIds(ContainerBuilder $container, string $allBusesParameter): array
    {
        $busIds = [];

        if ($container->hasAlias('messenger.default_bus')) {
            $busIds[] = (string) $container->getAlias('messenger.default_bus');
        }

        if ($container->hasParameter($allBusesParameter) && true === $container->getParameter($allBusesParameter)) {
            foreach (array_keys($container->findTaggedServiceIds('messenger.bus')) as $busId) {
                $busIds[] = $busId;
            }
        }

        return array_values(array_unique($busIds));
    }

    /**
     * @param list<string> $serviceIds
     */
    private function insert(ContainerBuilder $container, string $parameter, array $serviceIds): void
    {
        if (!$container->hasParameter($parameter)) {
            return;
        }

        /** @var list<array{id: string, arguments?: array<int|string, mixed>}> $middlewares */
        $middlewares = $container->getParameter($parameter);
        $middlewareIds = array_column($middlewares, 'id');
        $middlewareToInsert = [];

        foreach ($serviceIds as $serviceId) {
            // Inserting one that is listed by hand would trace every message twice.
            if (!$this->isListed($serviceId, $middlewareIds)) {
                $middlewareToInsert[] = ['id' => $serviceId];
            }
        }

        if ([] === $middlewareToInsert) {
            return;
        }

        // Outside doctrine_transaction and the like, whose flush after the handler can still fail the message.
        $position = 0;
        foreach ($middlewareIds as $key => $id) {
            if (\in_array($id, self::TERMINAL_MIDDLEWARE_IDS, true)) {
                break;
            }
            if (\in_array(str_replace('messenger.middleware.', '', $id), self::LEADING_MIDDLEWARE_IDS, true)) {
                $position = $key + 1;
            }
        }

        $newMiddlewares = [
            ...\array_slice($middlewares, 0, $position),
            ...$middlewareToInsert,
            ...\array_slice($middlewares, $position),
        ];

        $container->setParameter($parameter, $newMiddlewares);
    }

    /**
     * @param list<string> $middlewareIds
     */
    private function isListed(string $serviceId, array $middlewareIds): bool
    {
        foreach ([$serviceId, self::OPENTELEMETRY_MIDDLEWARE_IDS[$serviceId]] as $id) {
            if (\in_array($id, $middlewareIds, true) || \in_array('messenger.middleware.'.$id, $middlewareIds, true)) {
                return true;
            }
        }

        return false;
    }

    private function insertDispatchContext(ContainerBuilder $container, string $parameter): void
    {
        if (!$container->hasParameter($parameter) || !$container->has(self::DISPATCH_CONTEXT_ID)) {
            return;
        }

        /** @var list<array{id: string, arguments?: array<int|string, mixed>}> $middlewares */
        $middlewares = $container->getParameter($parameter);
        $ids = array_column($middlewares, 'id');

        if (\in_array(self::DISPATCH_CONTEXT_ID, $ids, true) || [] === array_intersect(['dispatch_after_current_bus', 'messenger.middleware.dispatch_after_current_bus'], $ids) || !$this->isListed('open_telemetry.messenger.middleware', $ids)) {
            return;
        }

        $container->setParameter($parameter, [['id' => self::DISPATCH_CONTEXT_ID], ...$middlewares]);
    }
}
