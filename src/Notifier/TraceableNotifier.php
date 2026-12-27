<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Notifier;

use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\RecipientInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\InternalOperation;

/** @internal */
final class TraceableNotifier implements NotifierInterface
{
    public function __construct(
        private readonly NotifierInterface $inner,
        private readonly InternalOperation $trace,
    ) {
    }

    public function send(Notification $notification, RecipientInterface ...$recipients): void
    {
        // getChannels() can run application code and can vary per recipient. Leave it to Symfony.
        $this->trace->run('notifier.send', function () use ($notification, $recipients): void {
            $this->inner->send($notification, ...$recipients);
        }, ['traceway.notifier.recipient_count' => \count($recipients)]);
    }
}
