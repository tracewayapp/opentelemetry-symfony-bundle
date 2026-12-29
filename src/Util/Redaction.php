<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

use Traceway\OpenTelemetryBundle\Doctrine\Middleware\SqlSummary;

/**
 * A field name has the same meaning in an HTTP header, a URL and structured log data.
 *
 * @internal
 */
final class Redaction
{
    public const MASK = 'REDACTED';

    private const CREDENTIALS = [
        'x-amz-signature', 'x-amz-credential', 'x-amz-security-token', 'sig', 'x-goog-signature',
        'x-goog-credential', 'awsaccesskeyid', 'signature', 'access_token', 'refresh_token', 'id_token',
        'token', 'api-key', 'api_key', 'apikey', 'key', 'auth', 'password', 'secret', 'client_secret',
        'authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'x-api-key', 'x-auth-token',
        'x-traceway-diagnostics', 'x-profile-token', 'baggage',
    ];

    /** @var array<string, true> */
    private static array $fields = [];
    /** @var array<string, true>|null */
    private static ?array $sensitiveLabels = null;

    /** @param list<string> $names */
    public static function configure(array $names): void
    {
        self::$fields = array_fill_keys(array_map(strtolower(...), $names), true);
        self::$sensitiveLabels = null;
    }

    /** Profile label keys can spell a credential such as "access_token" as "accessToken". */
    public static function sensitiveLabel(string $name): bool
    {
        if (null === self::$sensitiveLabels) {
            self::$sensitiveLabels = [];
            foreach (array_merge(self::CREDENTIALS, array_keys(self::$fields)) as $field) {
                self::$sensitiveLabels[str_replace(['-', '_', '.'], '', (string) $field)] = true;
            }
        }

        return isset(self::$sensitiveLabels[strtolower(str_replace('_', '', $name))]);
    }

    public static function sensitive(string $name): bool
    {
        $name = strtolower($name);

        return isset(self::$fields[$name]) || \in_array($name, self::CREDENTIALS, true);
    }

    public static function field(string $name, string $value): string
    {
        return self::sensitive($name) ? self::MASK : UrlSanitizer::sanitizeText($value);
    }

    public static function sql(string $sql, string $system, bool $sanitize): string
    {
        if (self::sensitive('db.query.text')) {
            return self::MASK;
        }

        return $sanitize ? SqlSummary::maskLiterals($sql, $system) : $sql;
    }

    /**
     * Limit both depth and total work for recursive arrays in tool arguments or normalized log data.
     *
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function structured(array $data): array
    {
        $remaining = 4096;

        return self::sanitizeArray($data, 0, $remaining);
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function sanitizeArray(array $data, int $depth, int &$remaining): array
    {
        $safe = [];
        // Monolog normalizes exceptions inside arbitrary context values as nested arrays.
        $exception = isset($data['class'], $data['file'], $data['code'], $data['message']);
        foreach ($data as $key => $value) {
            if (--$remaining < 0) {
                $safe[$key] = self::MASK;
                break;
            }
            $safe[$key] = match (true) {
                $exception && 'message' === $key && self::sensitive('exception.message') => self::MASK,
                $exception && 'trace' === $key && (self::sensitive('exception.stacktrace') || self::sensitive('exception.message')) => self::MASK,
                \is_string($key) && self::sensitive($key) => self::MASK,
                \is_array($value) => $depth < 12 ? self::sanitizeArray($value, $depth + 1, $remaining) : self::MASK,
                \is_string($value) => UrlSanitizer::sanitizeText($value),
                default => $value,
            };
        }

        return $safe;
    }
}
