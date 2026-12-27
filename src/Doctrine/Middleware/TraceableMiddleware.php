<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Driver\Middleware;

final class TraceableMiddleware implements Middleware
{
    private readonly ?DbSpanBudget $spanBudget;

    /**
     * @param DbSpanBudget|null $spanBudget Shared by the middlewares of all connections, since the cap is per trace
     */
    public function __construct(
        private readonly string $tracerName = 'opentelemetry-symfony',
        private readonly bool $recordStatements = true,
        private readonly bool $onlyWithParent = false,
        int $maxSpansPerTrace = 0,
        ?DbSpanBudget $spanBudget = null,
        private readonly bool $sanitizeStatements = false,
        private readonly int $minDurationMs = 0,
        private readonly bool $propagateContext = false,
        private readonly int $maxStatementLength = 0,
        private readonly ?QueryDiagnostics $diagnostics = null,
    ) {
        $this->spanBudget = $spanBudget ?? ($maxSpansPerTrace > 0 ? new DbSpanBudget($maxSpansPerTrace) : null);
    }

    public function wrap(DriverInterface $driver): DriverInterface
    {
        return new TraceableDriver(
            $driver,
            $this->tracerName,
            $this->recordStatements,
            $this->onlyWithParent,
            $this->spanBudget,
            $this->sanitizeStatements,
            $this->minDurationMs,
            $this->propagateContext,
            $this->maxStatementLength,
            $this->diagnostics,
        );
    }
}
