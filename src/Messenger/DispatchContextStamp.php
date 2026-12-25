<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use OpenTelemetry\Context\ContextInterface;
use Symfony\Component\Messenger\Stamp\NonSendableStampInterface;

/**
 * Remembers where a message with a DispatchAfterCurrentBusStamp was dispatched, for its delayed trip through the bus.
 *
 * @internal
 */
final class DispatchContextStamp implements NonSendableStampInterface
{
    public function __construct(
        public readonly ContextInterface $context,
    ) {
    }
}
