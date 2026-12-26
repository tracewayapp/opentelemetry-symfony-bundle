<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use OpenTelemetry\API\Metrics\UpDownCounterInterface;

/**
 * A consumer or delivery stays active until it stops or its owner is discarded.
 *
 * @internal
 */
final class ActiveCount
{
    /** @param array<non-empty-string, string> $attributes */
    public function __construct(
        private readonly UpDownCounterInterface $counter,
        private readonly array $attributes,
    ) {
        $this->counter->add(1, $this->attributes);
    }

    public function __destruct()
    {
        try {
            $this->counter->add(-1, $this->attributes);
        } catch (\Throwable) {
            // In particular, the SDK may have shut down before the worker.
        }
    }
}
