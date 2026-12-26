<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

/**
 * Redacts credentials and sensitive query parameters from URLs per OTel semconv.
 */
final class UrlSanitizer
{
    private const REDACTED = 'REDACTED';

    private const SENSITIVE_QUERY_PARAMS = [
        'x-amz-signature', 'x-amz-credential', 'x-amz-security-token', 'sig', 'x-goog-signature',
        'x-goog-credential', 'awsaccesskeyid', 'signature', 'access_token', 'refresh_token', 'id_token',
        'token', 'api-key', 'api_key', 'apikey', 'key', 'auth', 'password', 'secret', 'client_secret',
    ];

    /** @var list<string> lower case; set once at boot from traces.redacted_query_parameters */
    private static array $additionalParams = [];

    /**
     * @param list<string> $names
     */
    public static function redactAlso(array $names): void
    {
        self::$additionalParams = array_map(strtolower(...), $names);
    }

    public static function sanitizeUrl(string $url): string
    {
        $url = Utf8::scrub($url);
        // Greedy up to the last "@" before path/query so userinfo containing "@" is fully redacted.
        $sanitized = preg_replace(
            '#^([a-z][a-z0-9+.-]*://|//)[^/?\#]*@#i',
            '$1'.self::REDACTED.':'.self::REDACTED.'@',
            $url,
        ) ?? $url;

        $queryPos = strpos($sanitized, '?');
        if (false === $queryPos) {
            return $sanitized;
        }

        $fragmentPos = strpos($sanitized, '#', $queryPos);
        $query = false === $fragmentPos
            ? substr($sanitized, $queryPos + 1)
            : substr($sanitized, $queryPos + 1, $fragmentPos - $queryPos - 1);

        $sanitizedQuery = self::sanitizeQuery($query);
        if ($sanitizedQuery === $query) {
            return $sanitized;
        }

        return substr($sanitized, 0, $queryPos + 1)
            .$sanitizedQuery
            .(false === $fragmentPos ? '' : substr($sanitized, $fragmentPos));
    }

    /** Free text that may quote URLs. Also replaces invalid UTF-8, for which OTLP rejects the whole export. */
    public static function sanitizeText(string $text): string
    {
        $text = mb_scrub($text, 'UTF-8');

        return !str_contains($text, '://') ? $text : preg_replace_callback(
            '#\b[a-z][a-z0-9+.\-]{0,30}+://[^\s"\'`<>]++#i',
            static fn (array $url): string => self::sanitizeUrl($url[0]),
            $text,
        ) ?? '';
    }

    public static function sanitizeQuery(string $query): string
    {
        if ('' === $query) {
            return $query;
        }

        $pairs = explode('&', $query);
        $changed = false;

        foreach ($pairs as $i => $pair) {
            $eq = strpos($pair, '=');
            $key = false === $eq ? $pair : substr($pair, 0, $eq);

            $name = strtolower(urldecode($key));
            // PHP accepts both token=value and token[]=value.
            $base = strstr($name, '[', true) ?: $name;
            if (\in_array($base, self::SENSITIVE_QUERY_PARAMS, true) || \in_array($base, self::$additionalParams, true) || ($name !== $base && \in_array($name, self::$additionalParams, true))) {
                $pairs[$i] = $key.'='.self::REDACTED;
                $changed = true;
            }
        }

        return $changed ? implode('&', $pairs) : $query;
    }
}
