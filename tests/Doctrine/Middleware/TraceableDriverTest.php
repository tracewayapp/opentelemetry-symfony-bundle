<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Doctrine\Middleware;

use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableDriver;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class TraceableDriverTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testConnectReturnsVersionSpecificConnection(): void
    {
        $innerConnection = $this->createStub(Connection::class);
        $innerDriver = $this->createStub(DriverInterface::class);
        $innerDriver->method('connect')->willReturn($innerConnection);

        $driver = new TraceableDriver($innerDriver, 'test-tracer', false);
        $result = $driver->connect(['driver' => 'pdo_mysql', 'dbname' => 'shop', 'host' => 'db.local', 'port' => 3306]);

        $expected = interface_exists(\Doctrine\DBAL\VersionAwarePlatformDriver::class)
            ? \Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableConnectionDbal3::class
            : \Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableConnectionDbal4::class;

        self::assertInstanceOf($expected, $result);
    }

    #[DataProvider('dbSystemProvider')]
    public function testResolveDbSystem(string $driverParam, string $expectedSystem): void
    {
        $innerConnection = $this->createStub(Connection::class);
        $innerConnection->method('exec')->willReturn(0);
        $innerDriver = $this->createStub(DriverInterface::class);
        $innerDriver->method('connect')->willReturn($innerConnection);

        $driver = new TraceableDriver($innerDriver, 'test-tracer', false);
        $connection = $driver->connect(['driver' => $driverParam, 'dbname' => 'test_db']);

        $connection->exec('SELECT 1');

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame($expectedSystem, $attributes['db.system.name']);
        self::assertArrayNotHasKey('db.system', $attributes);
        self::assertSame(SpanKind::KIND_CLIENT, $this->exporter->getSpans()[0]->getKind());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dbSystemProvider(): iterable
    {
        yield 'pdo_mysql' => ['pdo_mysql', 'mysql'];
        yield 'mysqli' => ['mysqli', 'mysql'];
        yield 'pdo_pgsql' => ['pdo_pgsql', 'postgresql'];
        yield 'pdo_sqlite' => ['pdo_sqlite', 'sqlite'];
        yield 'sqlite3' => ['sqlite3', 'sqlite'];
        yield 'pdo_sqlsrv' => ['pdo_sqlsrv', 'microsoft.sql_server'];
        yield 'oci8' => ['oci8', 'oracle.db'];
        yield 'unknown_driver' => ['some_custom_driver', 'other_sql'];
        yield 'empty_driver' => ['', 'other_sql'];
    }

    public function testConnectWithoutOptionalParams(): void
    {
        $innerConnection = $this->createStub(Connection::class);
        $innerConnection->method('exec')->willReturn(0);
        $innerDriver = $this->createStub(DriverInterface::class);
        $innerDriver->method('connect')->willReturn($innerConnection);

        $driver = new TraceableDriver($innerDriver, 'test-tracer', false);
        $connection = $driver->connect([]);

        $connection->exec('SELECT 1');

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame('other_sql', $attributes['db.system.name']);
        self::assertArrayNotHasKey('db.system', $attributes);
        self::assertArrayNotHasKey('db.namespace', $attributes);
        self::assertArrayNotHasKey('server.address', $attributes);
        self::assertArrayNotHasKey('server.port', $attributes);
    }

    public function testFailedConnectionIsRecorded(): void
    {
        $failure = new class('Connection refused', 2002) extends \Exception implements DriverException {
            public function getSQLState(): ?string
            {
                return 'HY000';
            }
        };
        $inner = $this->createStub(DriverInterface::class);
        $inner->method('connect')->willThrowException($failure);

        try {
            (new TraceableDriver($inner, 'test', false))->connect(['driver' => 'pdo_mysql', 'dbname' => 'shop', 'host' => 'db.local']);
            self::fail('the exception reaches the caller');
        } catch (DriverException) {
        }

        $span = $this->exporter->getSpans()[0];
        self::assertSame('CONNECT shop', $span->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('2002', $span->getAttributes()->get('db.response.status_code'), 'the MySQL error number, not SQLSTATE');
        self::assertSame('db.local', $span->getAttributes()->get('server.address'));
    }

    public function testFailedConnectionOfAnUntracedPollLoopStaysQuiet(): void
    {
        $inner = $this->createStub(DriverInterface::class);
        $inner->method('connect')->willThrowException(new \RuntimeException('down'));

        try {
            (new TraceableDriver($inner, 'test', false, onlyWithParent: true))->connect(['driver' => 'pdo_mysql']);
        } catch (\RuntimeException) {
        }

        self::assertSame([], $this->exporter->getSpans());
    }

    public function testStatementTheServerRejectsWhilePreparingIsRecorded(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('prepare')->willThrowException(new \RuntimeException('no such table'));
        $inner = $this->createStub(DriverInterface::class);
        $inner->method('connect')->willReturn($connection);

        try {
            (new TraceableDriver($inner, 'test', false))->connect(['driver' => 'pdo_pgsql'])->prepare('SELECT * FROM missing WHERE id = ?');
            self::fail('the exception reaches the caller');
        } catch (\RuntimeException) {
        }

        self::assertCount(1, $this->exporter->getSpans());
        self::assertSame('SELECT missing', $this->exporter->getSpans()[0]->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $this->exporter->getSpans()[0]->getStatus()->getCode());
    }

    public function testANumericDatabaseNameIsAccepted(): void
    {
        $inner = $this->createStub(DriverInterface::class);
        $connection = $this->createStub(Connection::class);
        $connection->method('exec')->willReturn(1);
        $inner->method('connect')->willReturn($connection);

        (new TraceableDriver($inner, 'test', false))->connect(['driver' => 'pdo_mysql', 'dbname' => 2024])->exec('SELECT 1');

        self::assertSame('2024', $this->exporter->getSpans()[0]->getAttributes()->get('db.namespace'));
    }
}
