<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;

/** @internal */
final class DbTracingOptions
{
    public function __construct(
        public readonly string $tracerName,
        public readonly bool $recordStatements,
        public readonly bool $sanitizeStatements = false,
        public readonly bool $onlyWithParent = false,
        public readonly ?DbSpanBudget $spanBudget = null,
        public readonly int $minDurationMs = 0,
        public readonly bool $propagateContext = false,
        public readonly int $maxStatementLength = 0,
        public readonly ?QueryDiagnostics $diagnostics = null,
        public readonly ?InstrumentationSwitchInterface $switch = null,
    ) {
    }
}
