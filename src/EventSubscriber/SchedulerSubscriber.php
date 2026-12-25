<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use OpenTelemetry\API\Trace\SpanKind;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Event\FailureEvent;
use Symfony\Component\Scheduler\Event\PostRunEvent;
use Symfony\Component\Scheduler\Event\PreRunEvent;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Messenger\ScheduledRun;
use Traceway\OpenTelemetryBundle\Util\ClassName;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;

/**
 * Automatic Symfony Scheduler instrumentation.
 *
 * Listens to {@see PreRunEvent}, {@see PostRunEvent}, {@see FailureEvent} and
 * emits a CONSUMER span per scheduled task run, with OTel messaging semconv
 * attributes plus a Traceway-specific `scheduler.*` namespace for trigger
 * metadata (anticipating any future OTel scheduler semconv).
 *
 * Scheduler dispatches go through the Messenger bus, so
 * {@see \Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware} would
 * otherwise emit parallel generic PRODUCER and CONSUMER spans. That middleware
 * suppresses its own spans when the envelope carries a Symfony
 * {@see \Symfony\Component\Scheduler\Messenger\ScheduledStamp}, letting this
 * subscriber own the canonical span regardless of transport naming.
 *
 * Cancellation: {@see PreRunEvent::shouldCancel(true)} can be set by any
 * listener; the scheduler then skips the handler and neither Post nor
 * Failure fires. We register a low-priority PreRun listener that detects
 * this and ends the span with a `scheduler.cancelled` attribute so the
 * cancellation is observable.
 */
final class SchedulerSubscriber implements EventSubscriberInterface, ResetInterface
{
    use TracerAwareTrait;

    /** @var \SplObjectStorage<object, OpenSpan> */
    private \SplObjectStorage $spans;

    /** Transport the message being handled came from; null outside a worker. */
    private ?string $receiverName = null;

    private bool $isForwarded = false;

    public function __construct(
        private readonly string $tracerName = 'opentelemetry-symfony',
    ) {
        $this->spans = new \SplObjectStorage();
    }

    /**
     * @return array<string, list<array{0: string, 1: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            PreRunEvent::class => [
                ['onPreRun', 256],
                ['onPreRunLate', -256],
            ],
            PostRunEvent::class => [['onPostRun', 0]],
            FailureEvent::class => [['onFailure', 0]],
            // Ahead of Scheduler's own listener, which dispatches the events above from this one.
            WorkerMessageReceivedEvent::class => [['onMessageReceived', 256]],
        ];
    }

    public function onMessageReceived(WorkerMessageReceivedEvent $event): void
    {
        $this->receiverName = $event->getReceiverName();
        $this->isForwarded = ScheduledRun::isForwarded($event->getEnvelope());
    }

    public function onPreRun(PreRunEvent $event): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        $message = $event->getMessage();
        $context = $event->getMessageContext();
        $messageClass = $message::class;

        // Redispatched to another transport, a scheduled message is traced there as any other, under the run that sent it.
        if (null !== $this->receiverName && !ScheduledRun::isScheduleTransport($this->receiverName, $context->name)) {
            return;
        }

        // RecurringMessage reuses the same instance; close any stale entry before overwriting.
        if ($this->spans->offsetExists($message)) {
            $this->spans[$message]->end();
        }

        $builder = $this->getTracer()
            ->spanBuilder(\sprintf('%s %s', $this->isForwarded || $message instanceof RedispatchMessage ? 'redispatch' : 'process', ScheduledRun::taskName($message)))
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setAttribute('messaging.system', 'symfony_scheduler')
            ->setAttribute('messaging.system.name', 'symfony_scheduler')
            ->setAttribute('messaging.operation.name', 'process')
            ->setAttribute('messaging.operation.type', 'process')
            ->setAttribute('messaging.message.id', $context->id)
            ->setAttribute('messaging.message.class', $messageClass)
            ->setAttribute('messaging.destination.name', $context->name)
            ->setAttribute('scheduler.schedule.name', $context->name)
            ->setAttribute('scheduler.task.name', ScheduledRun::taskName($message))
            ->setAttribute('scheduler.trigger.type', ClassName::short($context->trigger::class))
            ->setAttribute('scheduler.trigger.expression', (string) $context->trigger)
            ->setAttribute('scheduler.triggered_at', $context->triggeredAt->format(\DateTimeInterface::ATOM));

        if (null !== $context->nextTriggerAt) {
            $builder->setAttribute('scheduler.trigger.next_run_at', $context->nextTriggerAt->format(\DateTimeInterface::ATOM));
        }

        $span = $builder->startSpan();
        $this->spans[$message] = OpenSpan::activate($this, $span, MainSpan::contextFor($span));
    }

    public function onPreRunLate(PreRunEvent $event): void
    {
        if (!$event->shouldCancel()) {
            return;
        }

        $message = $event->getMessage();
        if (!$this->spans->offsetExists($message)) {
            return;
        }

        $open = $this->spans[$message];
        $this->spans->offsetUnset($message);

        $open->span->setAttribute('scheduler.cancelled', true);
        $open->end();
    }

    public function onPostRun(PostRunEvent $event): void
    {
        $message = $event->getMessage();
        if (!$this->spans->offsetExists($message)) {
            return;
        }

        $open = $this->spans[$message];
        $this->spans->offsetUnset($message);

        $open->end();
    }

    public function onFailure(FailureEvent $event): void
    {
        $message = $event->getMessage();
        if (!$this->spans->offsetExists($message)) {
            return;
        }

        $open = $this->spans[$message];
        $this->spans->offsetUnset($message);

        $error = $event->getError();
        $commandLines = ScheduledRun::commandLines($message);
        SpanFailure::recordException($open->span, $error, $commandLines);
        $open->span->setAttribute('error.type', ErrorTypeResolver::resolve($error));

        if (!$event->shouldIgnore()) {
            SpanFailure::mark($open->span, $error, $commandLines);
        }

        $open->end();
    }

    public function __destruct()
    {
        OpenSpan::drain($this);
    }

    public function reset(): void
    {
        OpenSpan::drain($this);
        $this->spans = new \SplObjectStorage();
        $this->resetTracer();
    }
}
