<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\IBMDB2;
use Doctrine\DBAL\Driver\API\MySQL;
use Doctrine\DBAL\Driver\API\OCI;
use Doctrine\DBAL\Driver\API\PostgreSQL;
use Doctrine\DBAL\Driver\API\SQLite;
use Doctrine\DBAL\Driver\API\SQLSrv;

/**
 * @internal Maps Doctrine connection params to stable db.system.name enum values.
 */
final class DbSystemResolver
{
    private const FAMILIES = [
        MySQL\ExceptionConverter::class => 'mysql',
        PostgreSQL\ExceptionConverter::class => 'postgresql',
        SQLite\ExceptionConverter::class => 'sqlite',
        SQLSrv\ExceptionConverter::class => 'microsoft.sql_server',
        OCI\ExceptionConverter::class => 'oracle.db',
        IBMDB2\ExceptionConverter::class => 'ibm.db2',
    ];

    /**
     * The driver knows its own family even when the params do not: DoctrineBundle fills in pdo_mysql next to a custom driver_class.
     *
     * @param array<string, mixed> $params
     */
    public static function forDriver(Driver $driver, array $params): string
    {
        try {
            $family = self::FAMILIES[$driver->getExceptionConverter()::class] ?? null;
        } catch (\Throwable) {
            $family = null;
        }

        return null === $family || 'mysql' === $family && 'mariadb' === self::resolve($params) ? self::resolve($params) : $family;
    }

    /** Neither MySQL nor MariaDB is told apart by driver, and replica params carry no serverVersion; the open connection knows. */
    public static function forConnection(string $dbSystem, object $connection): string
    {
        if ('mysql' !== $dbSystem || !method_exists($connection, 'getServerVersion')) {
            return $dbSystem;
        }

        try {
            $version = $connection->getServerVersion();
        } catch (\Throwable) {
            return $dbSystem;
        }

        return \is_string($version) && false !== stripos($version, 'mariadb') ? 'mariadb' : $dbSystem;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function databaseName(array $params): ?string
    {
        // YAML reads "dbname: 2024" as a number.
        return \is_scalar($params['dbname'] ?? null) ? (string) $params['dbname'] : null;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function resolve(array $params): string
    {
        $driver = isset($params['driver']) && \is_string($params['driver']) ? strtolower($params['driver']) : '';
        $serverVersion = isset($params['serverVersion']) && \is_string($params['serverVersion']) ? strtolower($params['serverVersion']) : '';

        return match (true) {
            str_contains($driver, 'mysql') => str_contains($serverVersion, 'mariadb') ? 'mariadb' : 'mysql',
            str_contains($driver, 'pgsql') || str_contains($driver, 'postgres') => 'postgresql',
            str_contains($driver, 'sqlite') => 'sqlite',
            str_contains($driver, 'sqlsrv') || str_contains($driver, 'mssql') => 'microsoft.sql_server',
            str_contains($driver, 'oci') || str_contains($driver, 'oracle') => 'oracle.db',
            str_contains($driver, 'ibm') || str_contains($driver, 'db2') => 'ibm.db2',
            default => 'other_sql',
        };
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function serverAddress(array $params, ?string $dbSystem = null): ?string
    {
        if (!self::isNetworked($params, $dbSystem)) {
            return null;
        }

        foreach (['unix_socket', 'host'] as $name) {
            if (isset($params[$name]) && \is_string($params[$name]) && '' !== $params[$name]) {
                return $params[$name];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function serverPort(array $params, ?string $dbSystem = null): ?int
    {
        return self::isNetworked($params, $dbSystem) && empty($params['unix_socket']) && isset($params['port']) && is_numeric($params['port']) ? (int) $params['port'] : null;
    }

    /**
     * SQLite runs in-process: DBAL's DSN parser still fills in host=localhost for sqlite:/// URLs.
     *
     * @param array<string, mixed> $params
     */
    private static function isNetworked(array $params, ?string $dbSystem): bool
    {
        return 'sqlite' !== ($dbSystem ?? self::resolve($params));
    }
}
