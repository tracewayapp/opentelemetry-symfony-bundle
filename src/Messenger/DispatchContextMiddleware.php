<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use OpenTelemetry\Context\Context;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Goes in front of dispatch_after_current_bus, which holds a message back until the current one is handled, its span included.
 *
 * @internal
 */
final class DispatchContextMiddleware implements MiddlewareInterface
{
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (null !== $envelope->last(DispatchAfterCurrentBusStamp::class) && null === $envelope->last(DispatchContextStamp::class)) {
            $envelope = $envelope->with(new DispatchContextStamp(Context::getCurrent()));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
