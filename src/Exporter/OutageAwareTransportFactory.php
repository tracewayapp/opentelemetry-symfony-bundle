<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Exporter;

use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\SDK\Common\Export\TransportFactoryInterface;
use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Registry;

/**
 * Replaces the SDK's OTLP/HTTP transport factory; the SDK instantiates it without arguments, hence the static settings.
 *
 * @internal
 */
final class OutageAwareTransportFactory implements TransportFactoryInterface
{
    private static int $maxRetries = 0;
    private static int $cooldown = 0;
    private static string $directory = '';

    public static function register(int $maxRetries, int $cooldown, string $directory): void
    {
        if (!class_exists(OtlpHttpTransportFactory::class)) {
            return;
        }

        self::$maxRetries = $maxRetries;
        self::$cooldown = $cooldown;
        self::$directory = is_dir($directory) && is_writable($directory) ? $directory : sys_get_temp_dir();

        Registry::registerTransportFactory('http', self::class, true);
    }

    /** Seconds left without claiming a probe. Null when protection is off. */
    public static function remainingCooldown(string $endpoint): ?int
    {
        return self::marker($endpoint)?->remainingCooldown();
    }

    private static function marker(string $endpoint): ?OutageMarker
    {
        return 0 === self::$cooldown ? null : new OutageMarker($endpoint, self::$directory, self::$cooldown, sys_get_temp_dir() === self::$directory);
    }

    public function create(
        string $endpoint,
        string $contentType,
        array $headers = [],
        $compression = null,
        float $timeout = 10.,
        int $retryDelay = 100,
        int $maxRetries = 3,
        ?string $cacert = null,
        ?string $cert = null,
        ?string $key = null,
    ): TransportInterface {
        $transport = (new OtlpHttpTransportFactory())->create($endpoint, $contentType, $headers, $compression, $timeout, $retryDelay, min($maxRetries, self::$maxRetries), $cacert, $cert, $key);

        return new OutageAwareTransport($transport, self::marker($endpoint));
    }
}
