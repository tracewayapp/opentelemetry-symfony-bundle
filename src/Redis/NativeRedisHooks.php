<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Redis;

use Composer\InstalledVersions;
use OpenTelemetry\SDK\Sdk;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;

/**
 * Registers process-wide extension hooks once. Only clients configured by this container opt in.
 * No callback captures a client, a kernel or the telemetry service.
 *
 * @internal
 */
final class NativeRedisHooks
{
    private const HOOK = 'OpenTelemetry\\Instrumentation\\hook';

    /** @var array<string, true> */
    private static array $registered = [];

    /** @var \WeakMap<object, self>|null */
    private static ?\WeakMap $clients = null;

    /** @var \WeakMap<object, list<?OpenSpan>> */
    private \WeakMap $pending;

    public function __construct(private readonly RedisTelemetry $telemetry)
    {
        $this->reset();
    }

    public static function available(): bool
    {
        return \PHP_VERSION_ID >= 80200 && \extension_loaded('redis') && \function_exists(self::HOOK) && !self::managedByContrib();
    }

    public static function managedByContrib(): bool
    {
        if (!\function_exists(self::HOOK) || !class_exists(InstalledVersions::class)) {
            return false;
        }

        try {
            return (InstalledVersions::isInstalled('open-telemetry/opentelemetry-auto-redis') || InstalledVersions::isInstalled('mismatch/opentelemetry-auto-redis'))
                && !Sdk::isInstrumentationDisabled('redis');
        } catch (\Throwable) {
            // Avoid registering a second hook if the installed package list cannot be read.
            return true;
        }
    }

    public function configure(object $client): void
    {
        if (!self::available()) {
            return;
        }

        try {
            self::$clients ??= new \WeakMap();
            self::$clients[$client] = $this;
            $class = $client instanceof \RedisCluster ? 'RedisCluster' : 'Redis';
            if (isset(self::$registered[$class])) {
                return;
            }
            self::$registered[$class] = true;

            $hook = self::HOOK;
            foreach (RedisTelemetry::COMMANDS as $command) {
                $method = strtolower($command);
                if (!method_exists($class, $method)) {
                    continue;
                }

                $hook($class, $method,
                    static function (object $client) use ($command): void {
                        (self::$clients[$client] ?? null)?->before($client, $command);
                    },
                    static function (object $client, array $params, mixed $result, ?\Throwable $error): void {
                        (self::$clients[$client] ?? null)?->after($client, $error, false === $result);
                    }
                );
            }
        } catch (\Throwable) {
            Health::record('redis.hook.failure');
        }
    }

    public function reset(): void
    {
        $this->pending = new \WeakMap();
    }

    private function before(object $client, string $command): void
    {
        $key = \Fiber::getCurrent() ?? $client;
        $open = $this->telemetry->start($command);
        if (null === $open && !isset($this->pending[$key])) {
            return;
        }

        $this->pending[$key] ??= [];
        $this->pending[$key][] = $open;
    }

    private function after(object $client, ?\Throwable $error, bool $returnedFalse): void
    {
        $key = \Fiber::getCurrent() ?? $client;
        if (!isset($this->pending[$key])) {
            return;
        }

        $open = array_pop($this->pending[$key]);
        if ([] === $this->pending[$key]) {
            unset($this->pending[$key]);
        }

        // RedisCluster resets its error on each reply. Standalone Redis can retain a stale error.
        $errorResponse = false;
        if (null !== $open && $returnedFalse && null === $error && $client instanceof \RedisCluster) {
            try {
                $errorResponse = null !== $client->getLastError();
            } catch (\Throwable) {
                Health::record('redis.status.failure');
            }
        }

        RedisTelemetry::finish($open, $error, $errorResponse);
    }
}
