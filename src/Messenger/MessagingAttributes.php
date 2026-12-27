<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Traceway\OpenTelemetryBundle\Util\Redaction;

/** @internal The transport bridges are optional, so inspect stamps without loading their classes. */
final class MessagingAttributes
{
    private const BRIDGES = [
        'Amqp' => 'rabbitmq',
        'Redis' => 'redis',
        'AmazonSqs' => 'aws.sqs',
        'Doctrine' => 'doctrine',
    ];

    public function __construct(
        private readonly bool $legacy = false,
        private readonly ?string $consumerId = null,
        private readonly bool $routingKey = false,
    ) {
    }

    /** @return array<non-empty-string, string> */
    public function system(string $name): array
    {
        return ['messaging.system.name' => $name] + ($this->legacy ? ['messaging.system' => $name] : []);
    }

    /**
     * @param 'process'|'send' $operation
     *
     * @return array<non-empty-string, string>
     */
    public function metricOperation(string $operation): array
    {
        return ['messaging.operation.name' => $operation] + ($this->legacy ? ['messaging.operation.type' => $operation] : []);
    }

    public function receiver(Envelope $envelope): string
    {
        foreach (self::BRIDGES as $bridge => $system) {
            $stamp = 'Symfony\\Component\\Messenger\\Bridge\\'.$bridge.'\\Transport\\'.$bridge.'ReceivedStamp';
            if (isset($envelope->all()[$stamp])) {
                return $system;
            }
        }

        return 'symfony_messenger';
    }

    public function sender(SentStamp $stamp): string
    {
        foreach (self::BRIDGES as $bridge => $system) {
            if (str_starts_with($stamp->getSenderClass(), 'Symfony\\Component\\Messenger\\Bridge\\'.$bridge.'\\')) {
                return $system;
            }
        }

        return 'symfony_messenger';
    }

    /** @return array<non-empty-string, string|float> */
    public function details(Envelope $envelope, bool $received): array
    {
        $attributes = [];
        if ($received) {
            if (null !== $this->consumerId && '' !== $this->consumerId) {
                $attributes['messaging.client.id'] = Redaction::field('messaging.client.id', $this->consumerId);
            }
            if (null !== $seconds = $envelope->last(TraceContextStamp::class)?->elapsedSeconds()) {
                $attributes['traceway.messaging.queue.duration'] = $seconds;
            }
        }
        if ($this->routingKey) {
            $stamps = $envelope->all()['Symfony\Component\Messenger\Bridge\Amqp\Transport\Amqp'.($received ? 'Received' : '').'Stamp'] ?? [];
            $stamp = end($stamps);
            try {
                if ($stamp && $received && method_exists($stamp, 'getAmqpEnvelope')) {
                    $stamp = $stamp->getAmqpEnvelope();
                }
                if (\is_object($stamp) && method_exists($stamp, 'getRoutingKey') && \is_string($key = $stamp->getRoutingKey()) && '' !== $key) {
                    $attributes['rabbitmq.destination.routing_key'] = Redaction::field('rabbitmq.destination.routing_key', $key);
                }
            } catch (\Throwable) {
                // A transport need not expose its routing key.
            }
        }

        return $attributes;
    }
}
