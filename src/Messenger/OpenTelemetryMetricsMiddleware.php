<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\MeterAwareTrait;
use Traceway\OpenTelemetryBundle\Metrics\DurationBoundaries;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;

/**
 * Emits OpenTelemetry metrics for Symfony Messenger, on both the producer
 * (dispatch) and consumer (process) sides of the bus.
 *
 * Sibling of {@see OpenTelemetryMiddleware}. Lives on the same bus, wired via
 * the extension's prepend() when metrics.messenger.enabled. Dispatch is
 * detected by the absence of ReceivedStamp/ConsumedByWorkerStamp; consume by
 * their presence.
 *
 * Metrics (OTel messaging metrics semconv):
 *   Consume side:
 *     - messaging.process.duration             (Histogram, seconds)   [Development]
 *     - messaging.client.consumed.messages     (Counter,  {message})  [Development]
 *   Dispatch side:
 *     - messaging.client.operation.duration    (Histogram, seconds)   [Development]
 *     - messaging.client.sent.messages         (Counter,  {message})  [Development]
 *
 * Attributes:
 *   - messaging.system.name            (required) -> broker or "symfony_messenger"
 *   - messaging.operation.name          (required) -> "process" | "send"
 *   - messaging.operation.type          (client operation duration) -> "send"
 *   - messaging.destination.name        (conditional)
 *       consume: ReceivedStamp::getTransportName()
 *       dispatch: SentStamp::getSenderAlias() ?? SentStamp::getSenderClass()
 *   - error.type                        (conditional, on failure) -> exception FQCN (parent class for anonymous)
 *
 * excluded_queues matches the transport name on both sides (one config,
 * symmetric semantics).
 *
 * Scheduled messages (ScheduledStamp) are deliberately NOT excluded here,
 * unlike the trace middleware: SchedulerSubscriber has no metrics
 * counterpart, so this middleware is the only metrics coverage they get.
 */
final class OpenTelemetryMetricsMiddleware implements MiddlewareInterface, ResetInterface
{
    use MeterAwareTrait;
    private ?HistogramInterface $duration = null;
    private ?CounterInterface $messages = null;
    private ?HistogramInterface $dispatchDuration = null;
    private ?CounterInterface $dispatchSent = null;

    /** @var list<string> */
    private readonly array $excludedQueues;

    /**
     * @param string[] $excludedQueues Receiver names to skip (consume side only)
     */
    public function __construct(
        private readonly string $meterName = 'opentelemetry-symfony',
        array $excludedQueues = [],
        private readonly MessagingAttributes $messaging = new MessagingAttributes(),
        private readonly ?WorkerMetrics $worker = null,
    ) {
        $this->excludedQueues = array_values($excludedQueues);
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (FiberContext::isUnbound()) {
            return $stack->next()->handle($envelope, $stack);
        }
        if ($this->isConsuming($envelope)) {
            return $this->handleConsume($envelope, $stack);
        }

        return $this->handleDispatch($envelope, $stack);
    }

    public function reset(): void
    {
        $this->resetMeter();
        $this->duration = null;
        $this->messages = null;
        $this->dispatchDuration = null;
        $this->dispatchSent = null;
    }

    private function handleConsume(Envelope $envelope, StackInterface $stack): Envelope
    {
        /** @var ReceivedStamp|null $receivedStamp */
        $receivedStamp = $envelope->last(ReceivedStamp::class);
        // ConsumedByWorkerStamp-only envelopes have no transport name, so excluded_queues cannot match them.
        $destination = null !== $receivedStamp ? $receivedStamp->getTransportName() : null;

        // Flushing a batch is no delivery of its own: its messages are counted when their handler settles them.
        if ((null !== $destination && $this->isExcluded($destination)) || null !== $envelope->last(FlushBatchHandlersStamp::class)) {
            return $stack->next()->handle($envelope, $stack);
        }

        $start = hrtime(true);
        $system = $this->messaging->receiver($envelope);
        $active = $this->worker?->begin($envelope, $destination);
        $recorded = false;
        $record = function (?\Throwable $e) use ($system, $destination, $start, &$recorded, &$active): void {
            if ($recorded) {
                return;
            }
            $recorded = true;
            $active = null;

            try {
                $this->record($system, $destination, $start, $e);
            } catch (\Throwable) {
            }
        };

        $envelope = ObservedAckStamp::replaceIn($envelope, $record);

        try {
            $envelope = $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $e) {
            $record($e);

            throw $e;
        }

        if (null === $envelope->last(NoAutoAckStamp::class)) {
            $record(null);
        }

        return $envelope;
    }

    private function handleDispatch(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (null !== $this->worker) {
            // A metrics-only producer has no traceparent to carry the dispatch timestamp.
            $stamp = $envelope->last(TraceContextStamp::class);
            if (null === $stamp?->getSentAt()) {
                if (null !== $stamp) {
                    $envelope = $envelope->withoutAll(TraceContextStamp::class);
                }
                $envelope = $envelope->with(new TraceContextStamp($stamp?->getHeaders() ?? [], microtime(true)));
            }
        }

        $start = hrtime(true);
        $exception = null;

        try {
            $envelope = $stack->next()->handle($envelope, $stack);

            return $envelope;
        } catch (\Throwable $e) {
            $exception = $e;

            throw $e;
        } finally {
            try {
                $this->recordDispatch($envelope, $start, $exception);
            } catch (\Throwable) {
            }
        }
    }

    private function record(string $system, ?string $destination, int|float $start, ?\Throwable $exception): void
    {
        $attributes = $this->baseAttributes('process', $system);
        if (null !== $destination) {
            $attributes['messaging.destination.name'] = $destination;
        }
        if (null !== $exception) {
            $attributes['error.type'] = ErrorTypeResolver::resolve($exception);
        }

        $this->getMessagesCounter()->add(1, $attributes);

        $durationSeconds = (hrtime(true) - $start) / 1_000_000_000;
        $this->getDurationHistogram()->record($durationSeconds, $attributes);
    }

    private function recordDispatch(Envelope $envelope, int|float $start, ?\Throwable $exception): void
    {
        $base = $this->baseAttributes('send');
        if (null !== $exception) {
            $base['error.type'] = ErrorTypeResolver::resolve($exception);
        }

        $durationSeconds = (hrtime(true) - $start) / 1_000_000_000;

        $sentStamps = $envelope->all(SentStamp::class);

        // No SentStamp means no transport was involved (handled in-process with
        // no routing, or failed pre-send) — the spec forbids counting these in
        // sent.messages; failures still record duration so errors stay observable.
        if ([] === $sentStamps) {
            if (null !== $exception && !$exception instanceof HandlerFailedException) { // that one is no failed send
                $this->getDispatchDurationHistogram()->record($durationSeconds, $base + ['messaging.operation.type' => 'send']);
            }

            return;
        }

        foreach ($sentStamps as $stamp) {
            /** @var SentStamp $stamp */
            $destination = $stamp->getSenderAlias() ?? $stamp->getSenderClass();

            if ($this->isExcluded($destination)) {
                continue;
            }

            $attributes = $this->messaging->system($this->messaging->sender($stamp)) + $base;
            $attributes['messaging.destination.name'] = $destination;

            $this->getDispatchSentCounter()->add(1, $attributes);
            $this->getDispatchDurationHistogram()->record($durationSeconds, $attributes + ['messaging.operation.type' => 'send']);
        }
    }

    /**
     * @param 'process'|'send' $operation
     *
     * @return array<non-empty-string, string>
     */
    private function baseAttributes(string $operation, string $system = 'symfony_messenger'): array
    {
        return $this->messaging->system($system) + $this->messaging->metricOperation($operation);
    }

    private function isConsuming(Envelope $envelope): bool
    {
        return null !== $envelope->last(ReceivedStamp::class)
            || null !== $envelope->last(ConsumedByWorkerStamp::class);
    }

    private function isExcluded(string $destination): bool
    {
        return \in_array($destination, $this->excludedQueues, true);
    }

    private function getDurationHistogram(): HistogramInterface
    {
        return $this->duration ??= $this->getMeter()->createHistogram(
            $this->metricName('duration'),
            's',
            'Duration of messaging processing operations',
            ['ExplicitBucketBoundaries' => DurationBoundaries::SECONDS],
        );
    }

    private function getMessagesCounter(): CounterInterface
    {
        return $this->messages ??= $this->getMeter()->createCounter(
            $this->metricName('messages'),
            '{message}',
            'Number of messages processed by the consumer',
        );
    }

    private function getDispatchDurationHistogram(): HistogramInterface
    {
        return $this->dispatchDuration ??= $this->getMeter()->createHistogram(
            $this->metricName('dispatch_duration'),
            's',
            'Duration of messaging client send operations',
            ['ExplicitBucketBoundaries' => DurationBoundaries::SECONDS],
        );
    }

    private function getDispatchSentCounter(): CounterInterface
    {
        return $this->dispatchSent ??= $this->getMeter()->createCounter(
            $this->metricName('sent'),
            '{message}',
            'Number of messages sent to a transport',
        );
    }

    /**
     * Central metric name resolution. Ready for OTEL_SEMCONV_STABILITY_OPT_IN
     * dual-emit once messaging metrics semconv stabilizes.
     *
     * @param 'duration'|'messages'|'dispatch_duration'|'sent' $key
     */
    private function metricName(string $key): string
    {
        return match ($key) {
            'duration' => 'messaging.process.duration',
            'messages' => 'messaging.client.consumed.messages',
            'dispatch_duration' => 'messaging.client.operation.duration',
            'sent' => 'messaging.client.sent.messages',
        };
    }
}
