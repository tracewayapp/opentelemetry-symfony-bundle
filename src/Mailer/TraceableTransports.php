<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Mailer;

use OpenTelemetry\API\Trace\SpanKind;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Messenger\MessagingAttributes;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;

/**
 * Decorates the `mailer.transports` service (the {@see TransportInterface}
 * aggregate) to emit a CLIENT span around the transport send. Sibling of
 * {@see TraceableMailer}, which emits the higher-level PRODUCER span.
 *
 * X-Transport is read before delegation because {@see \Symfony\Component\Mailer\Transport\Transports}
 * removes the header before forwarding to the chosen transport.
 * {@see SentMessage::getMessageId()} is captured on success.
 *
 * Server address/port for SMTP transports would require per-transport
 * decoration via a compiler pass. Intentionally omitted — the value is
 * low-impact for the common single-transport case. Open an issue if your
 * setup needs it.
 */
final class TraceableTransports implements TransportInterface, ResetInterface
{
    use TracerAwareTrait;

    public function __construct(
        private readonly TransportInterface $decorated,
        private readonly string $tracerName = 'opentelemetry-symfony',
        private readonly MessagingAttributes $messaging = new MessagingAttributes(),
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        if (!$this->isEnabled()) {
            return $this->decorated->send($message, $envelope);
        }

        $transportName = TransportNameResolver::fromMessage($message);
        $spanName = null !== $transportName ? \sprintf('send %s', $transportName) : 'send';

        $builder = $this->getTracer()
            ->spanBuilder($spanName)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttributes($this->messaging->system('symfony_mailer'))
            ->setAttribute('messaging.operation.name', 'send')
            ->setAttribute('messaging.operation.type', 'send');

        if (null !== $transportName) {
            $builder->setAttribute('messaging.destination.name', $transportName);
        }

        $span = $builder->startSpan();
        $open = OpenSpan::activate($this, $span);

        try {
            $sent = $this->decorated->send($message, $envelope);
            if (null !== $sent && '' !== $sent->getMessageId()) {
                $span->setAttribute('messaging.message.id', $sent->getMessageId());
            }

            return $sent;
        } catch (\Throwable $e) {
            SpanFailure::record($span, $e);

            throw $e;
        } finally {
            $open->end();
        }
    }

    public function __toString(): string
    {
        return (string) $this->decorated;
    }

    // Symfony 8.2 tags mailer.transports kernel.reset with method "close", which decoration moves onto us.
    public function close(): void
    {
        if (method_exists($this->decorated, 'close')) {
            $this->decorated->close();
        }
    }

    public function reset(): void
    {
        $this->resetTracer();
    }
}
