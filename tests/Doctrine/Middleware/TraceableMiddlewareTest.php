<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Doctrine\Middleware;

use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Statement;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbSpanBudget;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableDriver;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableMiddleware;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class TraceableMiddlewareTest extends TestCase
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

    public function testWrapReturnsTraceableDriver(): void
    {
        $middleware = new TraceableMiddleware('test-tracer', false);
        $inner = $this->createStub(DriverInterface::class);

        $result = $middleware->wrap($inner);

        self::assertInstanceOf(TraceableDriver::class, $result);
    }

    public function testMaxSpansPerTraceCapsStatementsUnderOneTrace(): void
    {
        $connection = $this->connect(new TraceableMiddleware('test-tracer', false, false, 3));

        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('process MlFlats')->startSpan();
        $scope = $parent->activate();
        try {
            for ($i = 0; $i < 10; ++$i) {
                $connection->exec('UPDATE money_log SET amount = 1 WHERE id = '.$i);
            }
        } finally {
            $scope->detach();
            $parent->end();
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(4, $spans);
        self::assertSame('process MlFlats', $spans[3]->getName());
        self::assertSame(7, $spans[3]->getAttributes()->get(DbSpanBudget::DROPPED_ATTRIBUTE));
        foreach (\array_slice($spans, 0, 3) as $span) {
            self::assertSame('UPDATE money_log', $span->getName());
        }
    }

    public function testPreparedStatementsShareTheConnectionBudget(): void
    {
        $connection = $this->connect(new TraceableMiddleware('test-tracer', false, false, 2));

        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            $connection->exec('SELECT 1');
            $connection->prepare('UPDATE money_log SET amount = ? WHERE id = ?')->execute();
            $connection->prepare('UPDATE money_log SET amount = ? WHERE id = ?')->execute();
        } finally {
            $scope->detach();
            $parent->end();
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(3, $spans);
        self::assertSame(1, $spans[2]->getAttributes()->get(DbSpanBudget::DROPPED_ATTRIBUTE));
    }

    public function testPreparedStatementCanStartTracingAfterSdkInitialization(): void
    {
        Globals::reset();
        $statement = $this->connect(new TraceableMiddleware())->prepare('SELECT 1');
        $statement->execute();

        $this->setUpOTel();
        $statement->execute();
        self::assertCount(1, $this->exporter->getSpans());
    }

    private function connect(TraceableMiddleware $middleware): Connection
    {
        $statement = $this->createStub(Statement::class);
        $statement->method('execute')->willReturn($this->createStub(DriverInterface\Result::class));
        $innerConnection = $this->createStub(Connection::class);
        $innerConnection->method('exec')->willReturn(1);
        $innerConnection->method('prepare')->willReturn($statement);
        $innerDriver = $this->createStub(DriverInterface::class);
        $innerDriver->method('connect')->willReturn($innerConnection);

        return $middleware->wrap($innerDriver)->connect(['driver' => 'pdo_mysql', 'dbname' => 'app']);
    }

    public function testStatementsAddUpOnTheMainSpanWhetherOrNotTheyGetASpan(): void
    {
        $connection = $this->connect(new TraceableMiddleware('test-tracer', false, minDurationMs: 1000));

        $this->inRequest(static function () use ($connection): void {
            $connection->beginTransaction();
            $connection->exec('UPDATE money_log SET amount = 1');
            $connection->prepare('SELECT 1')->execute();
            $connection->commit();
        });

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans, 'every statement was faster than a second');
        self::assertSame(2, $spans[0]->getAttributes()->get('traceway.db.query.count'));
        self::assertGreaterThan(0, $spans[0]->getAttributes()->get('traceway.db.query.duration'));
    }

    public function testAFailedStatementGetsASpanHoweverFastItIs(): void
    {
        $inner = $this->createStub(Connection::class);
        $inner->method('exec')->willThrowException(new \RuntimeException('syntax error'));
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('connect')->willReturn($inner);
        $connection = (new TraceableMiddleware('test-tracer', false, minDurationMs: 1000))->wrap($driver)->connect([]);

        try {
            $connection->exec('SELEKT');
            self::fail('The exception goes on.');
        } catch (\RuntimeException) {
        }

        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testTraceContextIsAppendedToTheStatementTheDatabaseSees(): void
    {
        $sent = [];
        $inner = $this->createStub(Connection::class);
        $inner->method('exec')->willReturnCallback(static function (string $sql) use (&$sent): int {
            $sent[] = $sql;

            return 1;
        });
        $inner->method('prepare')->willReturnCallback(function (string $sql) use (&$sent): Statement {
            $sent[] = $sql;

            return $this->createStub(Statement::class);
        });
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('connect')->willReturn($inner);
        $connection = (new TraceableMiddleware('test-tracer', true, propagateContext: true))->wrap($driver)->connect([]);

        $connection->exec('SELECT 0');
        $this->inRequest(static function () use ($connection): void {
            $connection->exec('SELECT 1; ');
            $connection->prepare('SELECT 2');
        });

        self::assertSame('SELECT 0', $sent[0], 'no trace, no comment');
        self::assertMatchesRegularExpression("#^SELECT 1 /\\*traceparent='00-[0-9a-f]{32}-[0-9a-f]{16}-0[13]'\\*/; $#", $sent[1]);
        self::assertMatchesRegularExpression("#^SELECT 2 /\\*traceparent='00-[0-9a-f]{32}-[0-9a-f]{16}-0[13]'\\*/$#", $sent[2]);
        self::assertSame('SELECT 1; ', $this->exporter->getSpans()[1]->getAttributes()->get('db.query.text'), 'the span shows the statement of the application');
    }

    private function inRequest(\Closure $work): void
    {
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('GET /')->startSpan();
        $open = OpenSpan::activate($this, $span, MainSpan::contextFor($span));
        try {
            $work();
        } finally {
            $open->end();
        }
    }
}
