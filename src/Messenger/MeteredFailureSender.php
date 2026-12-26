<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/** @internal */
final class MeteredFailureSender implements SenderInterface
{
    public function __construct(
        private readonly SenderInterface $sender,
        private readonly WorkerMetrics $metrics,
        private readonly string $receiver,
    ) {
    }

    public function send(Envelope $envelope): Envelope
    {
        $sent = $this->sender->send($envelope);
        if ($this->receiver === $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName()) {
            $this->metrics->deadLettered($this->receiver);
        }

        return $sent;
    }
}
