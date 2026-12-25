<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Doctrine\Middleware;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\API\PostgreSQL\ExceptionConverter as PostgreSQLExceptionConverter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbSystemResolver;

final class DbSystemResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function paramsProvider(): iterable
    {
        yield 'pdo_mysql' => [['driver' => 'pdo_mysql'], 'mysql'];
        yield 'mysqli' => [['driver' => 'mysqli'], 'mysql'];
        yield 'mariadb via serverVersion' => [['driver' => 'pdo_mysql', 'serverVersion' => '10.11.2-MariaDB'], 'mariadb'];
        yield 'mariadb prefix serverVersion' => [['driver' => 'mysqli', 'serverVersion' => 'mariadb-10.6'], 'mariadb'];
        yield 'pdo_pgsql' => [['driver' => 'pdo_pgsql'], 'postgresql'];
        yield 'pgsql native' => [['driver' => 'pgsql'], 'postgresql'];
        yield 'pdo_sqlite' => [['driver' => 'pdo_sqlite'], 'sqlite'];
        yield 'sqlite3' => [['driver' => 'sqlite3'], 'sqlite'];
        yield 'pdo_sqlsrv' => [['driver' => 'pdo_sqlsrv'], 'microsoft.sql_server'];
        yield 'sqlsrv' => [['driver' => 'sqlsrv'], 'microsoft.sql_server'];
        yield 'oci8' => [['driver' => 'oci8'], 'oracle.db'];
        yield 'pdo_oci' => [['driver' => 'pdo_oci'], 'oracle.db'];
        yield 'ibm_db2' => [['driver' => 'ibm_db2'], 'ibm.db2'];
        yield 'unknown driver' => [['driver' => 'custom_driver'], 'other_sql'];
        yield 'empty driver' => [['driver' => ''], 'other_sql'];
        yield 'missing driver' => [[], 'other_sql'];
    }

    #[DataProvider('paramsProvider')]
    public function testResolve(array $params, string $expected): void
    {
        self::assertSame($expected, DbSystemResolver::resolve($params));
    }

    public function testNetworkedDatabaseKeepsItsServer(): void
    {
        $params = ['driver' => 'pdo_pgsql', 'host' => 'db.local', 'port' => '5432'];

        self::assertSame('db.local', DbSystemResolver::serverAddress($params));
        self::assertSame(5432, DbSystemResolver::serverPort($params));
    }

    public function testSqliteHasNoServerEvenWhenTheDsnParserFilledInLocalhost(): void
    {
        // DBAL parses sqlite:///var/data.db as host=localhost.
        $params = ['driver' => 'pdo_sqlite', 'host' => 'localhost', 'path' => '/var/data.db'];

        self::assertNull(DbSystemResolver::serverAddress($params));
        self::assertNull(DbSystemResolver::serverPort($params));
    }

    public function testTheDriversOwnFamilyWinsOverTheParams(): void
    {
        $driver = $this->createStub(Driver::class);
        $driver->method('getExceptionConverter')->willReturn(new PostgreSQLExceptionConverter());

        self::assertSame('postgresql', DbSystemResolver::forDriver($driver, ['driver' => 'pdo_mysql', 'driverClass' => 'App\\Driver']), 'DoctrineBundle fills in pdo_mysql by default');
    }

    public function testMariaDbIsRecognisedFromTheOpenConnection(): void
    {
        $connection = new class {
            public function getServerVersion(): string
            {
                return '11.4.2-MariaDB-ubu2404';
            }
        };

        self::assertSame('mariadb', DbSystemResolver::forConnection('mysql', $connection));
        self::assertSame('postgresql', DbSystemResolver::forConnection('postgresql', $connection));
        self::assertSame('mysql', DbSystemResolver::forConnection('mysql', new \stdClass()));
    }

    public function testUnixSocketIsTheServerAddress(): void
    {
        $params = ['driver' => 'pdo_mysql', 'host' => 'localhost', 'port' => 3306, 'unix_socket' => '/run/mysqld/mysqld.sock'];

        self::assertSame('/run/mysqld/mysqld.sock', DbSystemResolver::serverAddress($params));
        self::assertNull(DbSystemResolver::serverPort($params));
    }
}
