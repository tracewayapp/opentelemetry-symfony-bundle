<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

/** @internal Only SQL-derived data lives as long as a statement. Never store a span, context or tracing decision here. */
final class PreparedQuery
{
    public ?SqlSummary $summary = null;
    public ?string $masked = null;
    public ?string $fingerprint = null;
    public ?string $operation = null;
}
