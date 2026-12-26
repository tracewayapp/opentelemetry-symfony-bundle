<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use OpenTelemetry\API\Baggage\Baggage as SdkBaggage;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\FlushBatchHandlersStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Baggage;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanCustomization;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\ClassName;
use Traceway\OpenTelemetryBundle\Util\Redaction;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/**
 * OpenTelemetry middleware for Symfony Messenger.
 *
 * On dispatch: creates a PRODUCER span and injects the current trace context
 * into the envelope as a {@see TraceContextStamp} so it survives serialization
 * across transports.
 *
 * On consume: extracts the stamp and creates a CONSUMER span. When
 * {@see $rootSpans} is true the span has no parent, so task-oriented
 * backends (e.g. Traceway, Sentry) classify it as an independent job.
 */
final class OpenTelemetryMiddleware implements MiddlewareInterface, ResetInterface
{
    use TracerAwareTrait;

    /** Innermost message being processed, and how many messages of its batch were settled meanwhile. */
    private ?SpanInterface $processing = null;
    private int $settledInBatch = 0;

    /**
     * @param string       $tracerName               Instrumentation library name
     * @param bool         $rootSpans                When true, consumed messages create root spans (no parent)
     *                                               so task-oriented backends classify them as independent jobs
     * @param bool         $excludeScheduledMessages Leave messages coming straight from a schedule to
     *                                               {@see \Traceway\OpenTelemetryBundle\EventSubscriber\SchedulerSubscriber},
     *                                               which gives them a richer span. Enabled with scheduler instrumentation.
     * @param list<string> $excludedMessages         Message classes or interfaces skipped on both paths
     */
    public function __construct(
        private readonly string $tracerName = 'opentelemetry-symfony',
        private readonly bool $rootSpans = false,
        private readonly bool $excludeScheduledMessages = false,
        private readonly array $excludedMessages = [],
        private readonly MessagingAttributes $messaging = new MessagingAttributes(),
        private readonly ?SpanCustomization $customization = null,
        private readonly ?Baggage $baggage = null,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (FiberContext::isUnbound() || !$this->isEnabled()) {
            return $stack->next()->handle($envelope, $stack);
        }

        if ($this->isExcludedMessage($envelope)) {
            return $stack->next()->handle($envelope, $stack);
        }

        if ($this->excludeScheduledMessages && ScheduledRun::isDirect($envelope)) {
            return $stack->next()->handle(ScheduledRun::isForwarded($envelope) ? $this->withTraceContext($envelope) : $envelope, $stack);
        }

        if ($this->isConsuming($envelope)) {
            return $this->handleConsume($envelope, $stack);
        }

        return $this->handleDispatch($envelope, $stack);
    }

    private function isExcludedMessage(Envelope $envelope): bool
    {
        if ([] === $this->excludedMessages) {
            return false;
        }

        $message = $envelope->getMessage();
        foreach ($this->excludedMessages as $class) {
            if ($message instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Dispatch side: create a PRODUCER span and inject trace context into the envelope.
     */
    private function handleDispatch(Envelope $envelope, StackInterface $stack): Envelope
    {
        $messageClass = $envelope->getMessage()::class;
        $spanName = $this->resolveSpanName($messageClass, 'send');

        $dispatched = $envelope->last(DispatchContextStamp::class);
        $envelope = $envelope->withoutAll(DispatchContextStamp::class);

        $span = $this->getTracer()
            ->spanBuilder($spanName)
            ->setParent(null !== $dispatched ? $dispatched->context : Context::getCurrent())
            ->setSpanKind(SpanKind::KIND_PRODUCER)
            ->setAttributes($this->messaging->system('symfony_messenger'))
            ->setAttributes($this->messaging->details($envelope, false))
            ->setAttribute('messaging.operation.type', 'send')
            ->setAttribute('messaging.operation.name', 'send')
            ->setAttribute('messaging.message.class', $messageClass)
            ->startSpan();

        $this->customization?->apply($span, $envelope, $spanName);
        $open = OpenSpan::activate($this, $span);

        try {
            $envelope = $this->withTraceContext($envelope);
            $envelope = $stack->next()->handle($envelope, $stack);

            $destinations = $systems = [];
            foreach ($envelope->all(SentStamp::class) as $sentStamp) {
                /** @var SentStamp $sentStamp */
                $systems[$this->messaging->sender($sentStamp)] = true;
                $destination = $sentStamp->getSenderAlias() ?? $sentStamp->getSenderClass();
                if ('' !== $destination) {
                    $destinations[$destination] = true;
                }
            }

            if (1 === \count($systems)) {
                $span->setAttributes($this->messaging->system(array_key_first($systems)));
            }

            // Per semconv, destination is only set when it applies to the whole operation.
            if (1 === \count($destinations)) {
                $span->setAttribute('messaging.destination.name', array_key_first($destinations));
            }

            /** @var TransportMessageIdStamp|null $idStamp */
            $idStamp = $envelope->last(TransportMessageIdStamp::class);
            $messageId = $idStamp?->getId();
            if (\is_scalar($messageId) && '' !== (string) $messageId) {
                $span->setAttribute('messaging.message.id', Redaction::field('messaging.message.id', (string) $messageId));
            }

            return $envelope;
        } catch (\Throwable $e) {
            SpanFailure::record($span, $e, ScheduledRun::commandLines($envelope->getMessage()));

            throw $e;
        } finally {
            $open->end();
        }
    }

    /**
     * Consume side: create a span for the handled message.
     *
     * When rootSpans is false (default), the span is parented to the dispatching
     * trace via the stamp — standard distributed tracing behavior.
     *
     * When rootSpans is true, the span is created with no parent so task-oriented
     * backends (Traceway, Sentry) classify it as an independent job/task; the
     * producer context is preserved as a span link instead.
     */
    private function handleConsume(Envelope $envelope, StackInterface $stack): Envelope
    {
        $messageClass = $envelope->getMessage()::class;
        $traceStamp = $envelope->last(TraceStamp::class);
        $name = Utf8::scrub($traceStamp?->getName() ?? '');
        $spanName = '' !== $name ? 'process '.$name : $this->resolveSpanName($messageClass, 'process');
        $strategy = $traceStamp?->getStrategy() ?? ($this->rootSpans ? TraceStamp::LINK : TraceStamp::CONTINUE);
        // Not a delivery: the worker reuses the last message of a batch to tell its handler to process what it collected.
        $isBatchFlush = null !== $envelope->last(FlushBatchHandlersStamp::class);

        $tracer = $this->getTracer();

        $parentContext = Context::getRoot();
        $linkContext = null;

        /** @var TraceContextStamp|null $stamp */
        $stamp = $envelope->last(TraceContextStamp::class);
        if (null !== $stamp && [] !== $stamp->getHeaders()) {
            $extracted = $this->baggage?->extract($stamp->getHeaders(), $parentContext)
                ?? Globals::propagator()->extract($stamp->getHeaders(), null, $parentContext);
            if ($isBatchFlush) {
                // Its messages come from different traces, which the links added below lead to.
            } elseif (TraceStamp::LINK === $strategy) {
                $linkContext = Span::fromContext($extracted)->getContext();
            } else {
                $parentContext = $extracted;
            }
        }

        $builder = $tracer->spanBuilder($spanName)
            ->setParent($parentContext)
            ->setSpanKind(SpanKind::KIND_CONSUMER)
            ->setAttributes($this->messaging->system($this->messaging->receiver($envelope)))
            ->setAttributes($this->messaging->details($envelope, true))
            ->setAttribute('messaging.operation.type', 'process')
            ->setAttribute('messaging.operation.name', 'process')
            ->setAttribute('messaging.message.class', $messageClass);

        if (null !== $linkContext && $linkContext->isValid()) {
            $builder->addLink($linkContext);
        }

        /** @var ReceivedStamp|null $receivedStamp */
        $receivedStamp = $envelope->last(ReceivedStamp::class);
        if (null !== $receivedStamp) {
            $builder->setAttribute('messaging.destination.name', $receivedStamp->getTransportName());
        }

        /** @var TransportMessageIdStamp|null $idStamp */
        $idStamp = $envelope->last(TransportMessageIdStamp::class);
        $messageId = $idStamp?->getId();
        if (\is_scalar($messageId) && '' !== (string) $messageId) {
            $builder->setAttribute('messaging.message.id', Redaction::field('messaging.message.id', (string) $messageId));
        }

        $retryCount = $envelope->last(RedeliveryStamp::class)?->getRetryCount() ?? 0;
        if ($retryCount > 0) {
            $builder->setAttribute('messenger.retry_count', $retryCount);
        }

        $span = $builder->startSpan();
        $this->customization?->apply($span, $envelope, $spanName);
        $context = MainSpan::contextFor($span);
        if (null !== $this->baggage) {
            // A flush can combine deliveries from different tenants.
            $context = SdkBaggage::fromContext($isBatchFlush ? Context::getRoot() : ($extracted ?? Context::getRoot()))->storeInContext($context);
        }
        $open = OpenSpan::activate($this, $span, $context);

        $outer = $this->processing;
        $outerSettled = $this->settledInBatch;
        $this->processing = $span;
        $this->settledInBatch = 0;
        $isDeferred = $isIdleFlush = false;

        try {
            if (ScheduledRun::isForwarded($envelope)) {
                $envelope = $this->withTraceContext($envelope);
            }
            $envelope = $stack->next()->handle($isBatchFlush ? $envelope : $this->watchBatchOutcome($envelope, $open), $stack);
            $isDeferred = !$isBatchFlush && null !== $envelope->last(NoAutoAckStamp::class);
            // Workers also flush when there is nothing left to process; that span is dropped by never ending it.
            $isIdleFlush = $isBatchFlush && !$this->recordBatchSize($span);

            return $envelope;
        } catch (\Throwable $e) {
            if (!$isBatchFlush && null !== $envelope->last(ConsumedByWorkerStamp::class)) {
                FailedMessageContext::remember($e, $span);
            }
            SpanFailure::record($span, $e, ScheduledRun::commandLines($envelope->getMessage()));

            throw $e;
        } finally {
            if (!$isIdleFlush) {
                $this->recordBatchSize($span);
            }
            $this->processing = $outer;
            $this->settledInBatch = $outerSettled;

            // A batch handler that keeps the message for later decides its outcome then; see watchBatchOutcome().
            $isDeferred || $isIdleFlush ? $open->release() : $open->end();
        }
    }

    private function recordBatchSize(SpanInterface $span): bool
    {
        if (0 === $this->settledInBatch) {
            return false;
        }

        $span->setAttribute('messaging.batch.message_count', $this->settledInBatch);

        return true;
    }

    /** Ends a message's span when its batch handler acknowledges or rejects it, possibly while processing another one. */
    private function watchBatchOutcome(Envelope $envelope, OpenSpan $open): Envelope
    {
        return ObservedAckStamp::replaceIn($envelope, function (?\Throwable $e) use ($open): void {
            ++$this->settledInBatch;
            if (null !== $e) {
                FailedMessageContext::remember($e, $open->span);
            }

            if ($open->span !== $this->processing) {
                $this->processing?->addLink($open->span->getContext());
                if (null !== $e) {
                    SpanFailure::record($open->span, $e);
                }
                $open->end();
            }
        });
    }

    private function withTraceContext(Envelope $envelope): Envelope
    {
        $stamp = $envelope->last(TraceContextStamp::class);
        if (null !== $stamp && [] !== $stamp->getHeaders()) {
            if (null !== $this->baggage && $stamp->getHeaders() !== ($filtered = $this->baggage->filterHeaders($stamp->getHeaders()))) {
                return $envelope->withoutAll(TraceContextStamp::class)->with(new TraceContextStamp($filtered, $stamp->getSentAt()));
            }

            return $envelope;
        }

        $carrier = [];
        Globals::propagator()->inject($carrier, null, $this->baggage?->filtered(Context::getCurrent()));
        $headers = array_filter((array) $carrier, static fn (mixed $value, mixed $key): bool => \is_string($key) && \is_string($value), \ARRAY_FILTER_USE_BOTH);

        if ([] === $headers) {
            return $envelope;
        }
        if (null !== $stamp) {
            $envelope = $envelope->withoutAll(TraceContextStamp::class);
        }

        return $envelope->with(new TraceContextStamp($headers, $stamp?->getSentAt() ?? microtime(true)));
    }

    private function isConsuming(Envelope $envelope): bool
    {
        return null !== $envelope->last(ReceivedStamp::class)
            || null !== $envelope->last(ConsumedByWorkerStamp::class);
    }

    public function reset(): void
    {
        $this->resetTracer();
    }

    /**
     * Span name is "{operation} {ShortMessageClass}" — semconv operation-first
     * ordering, with the message class as the low-cardinality target so task
     * backends group per message type rather than per transport.
     *
     * @return non-empty-string
     */
    private function resolveSpanName(string $messageClass, string $operation): string
    {
        return \sprintf('%s %s', $operation, ClassName::short($messageClass));
    }
}
