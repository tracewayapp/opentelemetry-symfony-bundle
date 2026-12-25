<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Conformance;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\DriverManager;

final class DatabaseFactory
{
    public static function create(Middleware ...$middlewares): Connection
    {
        $configuration = new Configuration();
        $configuration->setMiddlewares(array_values($middlewares));

        return DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true, 'dbname' => 'shop'], $configuration);
    }
}
