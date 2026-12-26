<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Messenger logs the exception after the bus has unwound. Associate only that
 * exception with the consumer's IDs, without keeping a span or scope active.
 *
 * @internal
 */
final class FailedMessageContext implements EventSubscriberInterface
{
    /** @var \WeakMap<\Throwable, array{context: ContextInterface, event: \WeakReference<WorkerMessageFailedEvent>|null}>|null */
    private static ?\WeakMap $contexts = null;

    /** @return array<class-string, list<array{string, int}>> */
    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => [['open', 4096], ['close', -4096]]];
    }

    public static function remember(\Throwable $error, SpanInterface $span): void
    {
        $context = $span->getContext();
        if ($context->isValid()) {
            self::$contexts ??= new \WeakMap();
            self::$contexts[$error] = [
                'context' => Span::wrap($context)->storeInContext(Context::getRoot()),
                'event' => null,
            ];
        }
    }

    /** @param array<mixed> $extra */
    public static function forException(mixed $error, array $extra = []): ?ContextInterface
    {
        if (!$error instanceof \Throwable || !isset(self::$contexts[$error])) {
            return null;
        }

        $entry = self::$contexts[$error];
        if (null !== $entry['event']?->get()) {
            return $entry['context'];
        }

        // Monolog can flush a buffer after the worker has moved on. Only trust
        // a processed record whose two IDs match this exact exception.
        $ids = Span::fromContext($entry['context'])->getContext();

        return ($extra['trace_id'] ?? null) === $ids->getTraceId() && ($extra['span_id'] ?? null) === $ids->getSpanId() ? $entry['context'] : null;
    }

    public function open(WorkerMessageFailedEvent $event): void
    {
        $error = $event->getThrowable();
        if (isset(self::$contexts[$error])) {
            // A retry sender can throw before the low-priority listener runs.
            self::$contexts[$error]['event'] = \WeakReference::create($event);
        }
    }

    public function close(WorkerMessageFailedEvent $event): void
    {
        $error = $event->getThrowable();
        if (isset(self::$contexts[$error])) {
            self::$contexts[$error]['event'] = null;
        }
    }
}
