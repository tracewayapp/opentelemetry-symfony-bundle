<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Traceway\OpenTelemetryBundle\Doctrine\Metrics\DbMetricRecorder;

final class MeteredDriver extends AbstractDriverMiddleware
{
    public function __construct(
        Driver $driver,
        private readonly string $meterName,
    ) {
        parent::__construct($driver);
    }

    public function connect(array $params): Connection
    {
        $start = hrtime(true);
        $dbSystem = DbSystemResolver::forDriver($this, $params);

        try {
            $connection = parent::connect($params);
        } catch (\Throwable $e) {
            $this->recorder($dbSystem, $params)->record('CONNECT', $start, $e);

            throw $e;
        }

        $recorder = $this->recorder(DbSystemResolver::forConnection($dbSystem, $connection), $params);

        return self::isDbal4()
            ? new MeteredConnectionDbal4($connection, $recorder)
            : new MeteredConnectionDbal3($connection, $recorder);
    }

    private static function isDbal4(): bool
    {
        /** @var bool|null $result */
        static $result = null;

        return $result ??= !interface_exists(\Doctrine\DBAL\VersionAwarePlatformDriver::class);
    }

    /** @param array<string, mixed> $params */
    private function recorder(string $dbSystem, array $params): DbMetricRecorder
    {
        $dbName = DbSystemResolver::databaseName($params);

        return new DbMetricRecorder(
            $this->meterName,
            $dbSystem,
            \is_string($dbName) ? $dbName : null,
            DbSystemResolver::serverAddress($params, $dbSystem),
            DbSystemResolver::serverPort($params, $dbSystem),
        );
    }
}
