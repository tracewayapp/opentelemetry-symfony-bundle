<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;

/**
 * Appends the trace context to a statement in the format of SQL commenter, which semconv names for databases.
 *
 * @internal
 */
final class SqlComment
{
    public static function append(string $sql): string
    {
        if (!Span::getCurrent()->getContext()->isSampled()) {
            return $sql;
        }

        $carrier = [];
        Globals::propagator()->inject($carrier);

        $pairs = [];
        foreach ((array) $carrier as $key => $value) {
            // Baggage may come from anybody, and is of no use to a database.
            if (\is_string($key) && \is_string($value) && 'baggage' !== $key) {
                $pairs[] = rawurlencode($key)."='".rawurlencode($value)."'";
            }
        }

        if ([] === $pairs) {
            return $sql;
        }

        sort($pairs);
        $statement = rtrim($sql, "; \t\r\n");

        return $statement.' /*'.implode(',', $pairs).'*/'.substr($sql, \strlen($statement));
    }
}
