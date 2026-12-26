<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\GaugeInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\UpDownCounterInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageRetriedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\Worker;
use Traceway\OpenTelemetryBundle\Instrumentation\MeterAwareTrait;
use Traceway\OpenTelemetryBundle\Metrics\DurationBoundaries;

/**
 * Tracks the lifetime of each worker across Symfony's per-message service resets.
 *
 * @internal
 */
final class WorkerMetrics implements EventSubscriberInterface
{
    use MeterAwareTrait;

    /** @var \WeakMap<Worker, list<ActiveCount>> */
    private readonly \WeakMap $workers;

    private ?UpDownCounterInterface $consumers = null;
    private ?UpDownCounterInterface $inFlight = null;
    private ?GaugeInterface $memory = null;
    private ?HistogramInterface $delay = null;

    /** @var array<string, CounterInterface> */
    private array $counters = [];

    /** @param list<string> $excludedQueues */
    public function __construct(
        private readonly string $meterName = 'opentelemetry-symfony',
        private readonly array $excludedQueues = [],
    ) {
        $this->workers = new \WeakMap();
    }

    /** @return array<class-string, array{string, int}> */
    public static function getSubscribedEvents(): array
    {
        return [
            WorkerStartedEvent::class => ['onStart', 128],
            WorkerStoppedEvent::class => ['onStop', 128],
            WorkerRunningEvent::class => ['onRunning', 128],
            // Count every failed attempt, even if the retry or failure transport then throws.
            WorkerMessageFailedEvent::class => ['onFailed', 128],
            WorkerMessageRetriedEvent::class => ['onRetried', 0],
        ];
    }

    public function onStart(WorkerStartedEvent $event): void
    {
        $worker = $event->getWorker();
        if (isset($this->workers[$worker])) {
            return;
        }

        $active = [];
        foreach ($worker->getMetadata()->getTransportNames() as $name) {
            if (!\is_string($name) || \in_array($name, $this->excludedQueues, true)) {
                continue;
            }

            try {
                $this->consumers ??= $this->getMeter()->createUpDownCounter('traceway.messaging.consumers.active', '{consumer}', 'Workers listening on each transport');
                $active[] = new ActiveCount($this->consumers, ['messaging.destination.name' => $name]);
            } catch (\Throwable) {
            }
        }

        if ([] !== $active) {
            $this->workers[$worker] = $active;
            $this->recordMemory();
        }
    }

    public function onStop(WorkerStoppedEvent $event): void
    {
        unset($this->workers[$event->getWorker()]);
    }

    public function onRunning(WorkerRunningEvent $event): void
    {
        if (isset($this->workers[$event->getWorker()])) {
            $this->recordMemory();
        }
    }

    private function recordMemory(): void
    {
        try {
            $this->memory ??= $this->getMeter()->createGauge('traceway.messaging.worker.memory', 'By', 'Live PHP memory used by the worker process');
            $this->memory->record(memory_get_usage());
        } catch (\Throwable) {
        }
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        $this->count('failed', $event->getReceiverName());
    }

    public function onRetried(WorkerMessageRetriedEvent $event): void
    {
        $this->count('retried', $event->getReceiverName());
    }

    public function deadLettered(string $receiver): void
    {
        $this->count('dead_lettered', $receiver);
    }

    /** @param 'failed'|'retried'|'dead_lettered' $outcome */
    private function count(string $outcome, string $receiver): void
    {
        if (\in_array($receiver, $this->excludedQueues, true)) {
            return;
        }

        try {
            $this->counters[$outcome] ??= $this->getMeter()->createCounter('traceway.messaging.messages.'.$outcome, '{message}');
            $this->counters[$outcome]->add(1, ['messaging.destination.name' => $receiver]);
        } catch (\Throwable) {
        }
    }

    /** Called only for actual deliveries on the instrumented buses. */
    public function begin(Envelope $envelope, ?string $destination): ?ActiveCount
    {
        $attributes = null === $destination ? [] : ['messaging.destination.name' => $destination];

        try {
            if (null !== $seconds = $envelope->last(TraceContextStamp::class)?->elapsedSeconds()) {
                $this->delay ??= $this->getMeter()->createHistogram(
                    'traceway.messaging.queue.duration',
                    's',
                    'Time from dispatch to processing, including delays and retries',
                    ['ExplicitBucketBoundaries' => [...DurationBoundaries::SECONDS, 30, 60, 300, 900, 3600]],
                );
                $this->delay->record($seconds, $attributes);
            }

            $this->inFlight ??= $this->getMeter()->createUpDownCounter('traceway.messaging.messages.in_flight', '{message}', 'Messages awaiting a handler outcome');

            return new ActiveCount($this->inFlight, $attributes);
        } catch (\Throwable) {
            return null;
        }
    }
}
