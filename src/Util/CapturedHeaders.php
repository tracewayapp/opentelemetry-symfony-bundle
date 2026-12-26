<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

/**
 * Turns an allow-list of header names into http.request.header.* / http.response.header.* attributes.
 *
 * @internal
 */
final class CapturedHeaders
{
    public const REQUEST = 'http.request.header.';
    public const RESPONSE = 'http.response.header.';

    /** Recorded as present, never with their value. */
    private const CREDENTIALS = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'x-api-key', 'x-auth-token', 'x-traceway-diagnostics', 'x-profile-token'];

    /** The OTLP exporter encodes non-UTF-8 strings as bytes, but HTTP attributes require strings. */
    public static function text(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
    }

    /**
     * @param self::REQUEST|self::RESPONSE   $prefix
     * @param list<string>                   $names
     * @param \Closure(string): list<string> $values
     *
     * @return array<non-empty-string, list<string>>
     */
    public static function attributes(string $prefix, array $names, \Closure $values): array
    {
        $attributes = [];
        foreach ($names as $name) {
            $name = strtolower($name);
            $captured = $values($name);
            if ([] !== $captured) {
                $attributes[$prefix.$name] = \in_array($name, self::CREDENTIALS, true) ? ['REDACTED'] : array_map(self::text(...), $captured);
            }
        }

        return $attributes;
    }

    /**
     * @param array<mixed> $headers lower-cased name => value or list of values
     *
     * @return list<string>
     */
    public static function fromArray(array $headers, string $name): array
    {
        $values = $headers[$name] ?? [];

        return array_values(array_map(strval(...), array_filter(\is_array($values) ? $values : [$values], is_scalar(...))));
    }
}
