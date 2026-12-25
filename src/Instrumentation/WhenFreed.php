<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

/**
 * Runs a callback once nothing refers to it anymore: as a WeakMap value, when the object it is kept for is gone.
 *
 * @internal
 */
final class WhenFreed
{
    /**
     * @param \Closure(): void $callback
     */
    public function __construct(
        private readonly \Closure $callback,
    ) {
    }

    public function __destruct()
    {
        ($this->callback)();
    }
}
