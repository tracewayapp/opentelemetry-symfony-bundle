<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Messenger;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Traceway\OpenTelemetryBundle\Messenger\MessagingAttributes;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextStamp;

final class MessagingAttributesTest extends TestCase
{
    public function testSenderIdentificationAndMigrationSwitch(): void
    {
        $attributes = new MessagingAttributes();
        foreach (['Amqp' => 'rabbitmq', 'Doctrine' => 'doctrine', 'Redis' => 'redis', 'AmazonSqs' => 'aws.sqs'] as $bridge => $expected) {
            $sender = new SentStamp("Symfony\\Component\\Messenger\\Bridge\\{$bridge}\\Transport\\{$bridge}Transport");
            self::assertSame(['messaging.system.name' => $expected], $attributes->system($attributes->sender($sender)));
        }
        self::assertSame('symfony_messenger', $attributes->sender(new SentStamp(self::class)));
        self::assertSame(['messaging.system.name' => 'redis', 'messaging.system' => 'redis'], (new MessagingAttributes(true))->system('redis'));
    }

    public function testDelayAndConsumerOnlyApplyToReceivedMessages(): void
    {
        $attributes = new MessagingAttributes(consumerId: 'worker-a');
        $message = new Envelope(new \stdClass(), [new TraceContextStamp([], microtime(true) - 2)]);
        self::assertSame([], $attributes->details($message, false));
        self::assertSame('symfony_messenger', $attributes->receiver($message));
        $details = $attributes->details($message, true);
        self::assertSame('worker-a', $details['messaging.client.id']);
        self::assertGreaterThanOrEqual(2, $details['traceway.messaging.queue.duration']);
        foreach ([null, -1, microtime(true) + 60] as $timestamp) {
            $envelope = $message->with(new TraceContextStamp([], $timestamp));
            self::assertSame(['messaging.client.id' => 'worker-a'], $attributes->details($envelope, true));
        }
    }
}
