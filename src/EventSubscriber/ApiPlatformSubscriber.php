<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\IntegrationEvent;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Util\ClassName;

/** @internal Read operation metadata after API Platform has resolved the request. */
final class ApiPlatformSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -192]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest() || !($operation = $event->getRequest()->attributes->get('_api_operation')) instanceof Operation) {
            return;
        }

        try {
            if (FiberContext::isUnbound()) {
                return;
            }

            $span = MainSpan::current();
            if (null === $span || !$span->isRecording()) {
                return;
            }
            $resource = $operation->getShortName();
            if (null === $resource && null !== $class = $operation->getClass()) {
                $resource = ClassName::short($class);
            }
            $attributes = [
                'traceway.api_platform.operation' => IntegrationEvent::identifier($operation->getName()) ?? IntegrationEvent::identifier(ClassName::short($operation::class)) ?? 'operation',
                'traceway.api_platform.collection' => $operation instanceof CollectionOperationInterface,
            ];
            if (null !== $resource = IntegrationEvent::identifier($resource)) {
                $attributes['traceway.api_platform.resource'] = $resource;
            }
            $span->setAttributes($attributes);
        } catch (\Throwable) {
            Health::record('api_platform.metadata.failure');
        }
    }
}
