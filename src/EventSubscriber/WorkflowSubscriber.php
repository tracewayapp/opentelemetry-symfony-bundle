<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\WorkflowEvents;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\IntegrationEvent;

/** @internal */
final class WorkflowSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Workflow also dispatches workflow-specific and transition-specific variants.
        return [WorkflowEvents::COMPLETED => 'onCompleted'];
    }

    public function onCompleted(CompletedEvent $event): void
    {
        try {
            if (null === $span = IntegrationEvent::target()) {
                return;
            }

            $span->addEvent('traceway.workflow.completed', array_filter([
                'traceway.workflow.name' => IntegrationEvent::identifier($event->getWorkflowName()),
                'traceway.workflow.transition' => IntegrationEvent::identifier($event->getTransition()?->getName()),
            ]));
        } catch (\Throwable) {
            Health::record('workflow.event.failure');
        }
    }
}
