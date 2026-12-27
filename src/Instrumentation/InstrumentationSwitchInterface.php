<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

/**
 * Decide whether to trace an operation using the current request or worker context.
 * Both arguments are fixed names. No SQL, cache key or template name is passed.
 */
interface InstrumentationSwitchInterface
{
    public function isActive(string $integration, string $operation): bool;
}
