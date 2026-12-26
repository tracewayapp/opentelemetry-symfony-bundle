<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

interface SpanNameResolverInterface
{
    /** Return a low-cardinality name or null to keep the default. */
    public function resolve(object $subject, string $default): ?string;
}
