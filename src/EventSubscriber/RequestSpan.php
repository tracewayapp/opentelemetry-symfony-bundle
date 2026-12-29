<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use OpenTelemetry\Context\ContextInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;

/** @internal Held by a weak request key. Never retain the request itself here. */
final class RequestSpan
{
    public bool $responded = false;

    public function __construct(
        public readonly OpenSpan $open,
        public readonly ContextInterface $context,
    ) {
    }

    public function __destruct()
    {
        // HttpCache can finish a request without a terminate event. A request still
        // in progress has no end timestamp and belongs to reset() or shutdown.
        if (null !== $this->open->endTimestamp) {
            $this->open->endUnfinished();
        }
    }
}
