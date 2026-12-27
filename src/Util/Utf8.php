<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

/**
 * Keeps names, keys and values valid for OTLP, which drops a whole batch for one bad name or key.
 *
 * @internal
 */
final class Utf8
{
    /** @return ($text is non-empty-string ? non-empty-string : string) */
    public static function scrub(string $text): string
    {
        return mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
    }

    /**
     * @template T
     *
     * @param iterable<array-key, T> $attributes
     *
     * @return array<non-empty-string, T|string>
     */
    public static function attributes(iterable $attributes): array
    {
        $clean = [];
        foreach ($attributes as $key => $value) {
            // OpenTelemetry forbids the empty key.
            if ('' !== $key = self::scrub((string) $key)) {
                $clean[$key] = \is_string($value) ? self::scrub($value) : $value;
            }
        }

        return $clean;
    }

    /** Like mb_strcut(), which symfony/polyfill-mbstring lacks: at most this many bytes, and no half character at the end. */
    public static function cut(string $text, int $maxBytes): string
    {
        if (\strlen($text) > $maxBytes) {
            $text = substr($text, 0, $maxBytes);
            $text = preg_replace('/(?:[\xC2-\xDF]|[\xE0-\xEF][\x80-\xBF]?|[\xF0-\xF4][\x80-\xBF]{0,2})\z/', '', $text) ?? '';
        }

        return self::scrub($text);
    }
}
