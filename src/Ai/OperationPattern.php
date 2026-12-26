<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

/** @internal Operation names use a literal match except for the "*" wildcard. */
final class OperationPattern
{
    public static function valid(mixed $pattern): bool
    {
        return \is_string($pattern) && '' !== $pattern && \strlen($pattern) <= 255
            && !str_contains($pattern, '**') && 0 === preg_match('/[\x00-\x20\x7f?\[\]]/', $pattern);
    }

    /** @param list<string> $patterns */
    public static function matches(string|object $operation, array $patterns): bool
    {
        $name = \is_object($operation) ? $operation::class : $operation;
        foreach ($patterns as $pattern) {
            if (str_contains($pattern, '*')) {
                // Backslashes in PHP class names are namespace separators.
                if (fnmatch($pattern, $name, \FNM_NOESCAPE)) {
                    return true;
                }
            } elseif ($name === $pattern || (\is_object($operation) && $operation instanceof $pattern)) {
                return true;
            }
        }

        return false;
    }
}
