<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Doctrine\Middleware;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver as DriverInterface;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\DriverManager;
use OpenTelemetry\API\Globals;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbSpanBudget;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\MeteredMiddleware;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\QueryDiagnostics;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableDriver;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableMiddleware;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Util\Redaction;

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

    public function testInactiveMiddlewareLeavesTheDriverUntouched(): void
    {
        $driver = $this->createStub(DriverInterface::class);
        $switch = $this->createMock(InstrumentationSwitchInterface::class);
        $switch->expects(self::never())->method('isActive');
        $middleware = new TraceableMiddleware(active: false, switch: $switch);

        self::assertSame($driver, $middleware->wrap($driver));
    }

    public function testSkippingTracesDoesNotSuppressIndependentDatabaseMetrics(): void
    {
        $inner = $this->createStub(Connection::class);
        $inner->method('exec')->willReturn(1);
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('connect')->willReturn($inner);
        $metered = (new MeteredMiddleware('test'))->wrap($driver);
        $switch = $this->createStub(InstrumentationSwitchInterface::class);
        $switch->method('isActive')->willReturn(false);
        $wrapped = (new TraceableMiddleware(switch: $switch))->wrap($metered);

        self::assertSame(1, $wrapped->connect(['driver' => 'pdo_sqlite'])->exec('UPDATE items SET amount = 1'));
        self::assertSame([], $this->exporter->getSpans());
        $points = [...$this->collectMetrics()['db.client.operation.duration']->data->dataPoints];
        self::assertCount(1, $points);
        self::assertSame('UPDATE', $points[0]->attributes->get('db.operation.name'));
    }

    public function testEachStatementExecutionUsesTheCurrentDecisionAndOnlyApprovedWorkIsRecorded(): void
    {
        $operations = [];
        $enabled = false;
        $switch = $this->createStub(InstrumentationSwitchInterface::class);
        $switch->method('isActive')->willReturnCallback(static function (string $integration, string $operation) use (&$operations, &$enabled): bool {
            $operations[] = $integration.'.'.$operation;

            return $enabled;
        });
        $middleware = new TraceableMiddleware(
            maxSpansPerTrace: 2,
            propagateContext: true,
            diagnostics: new QueryDiagnostics(slowQueryMs: 0),
            switch: $switch,
        );
        $statement = $this->createStub(Statement::class);
        $statement->method('execute')->willReturn($this->createStub(DriverInterface\Result::class));
        $inner = $this->createMock(Connection::class);
        $inner->expects(self::once())->method('prepare')->with('SELECT 1')->willReturn($statement);
        $inner->expects(self::once())->method('query')->with('SELECT 2')->willReturn($this->createStub(DriverInterface\Result::class));
        $inner->expects(self::once())->method('exec')->with(self::stringContains("/*traceparent='"))->willReturn(1);
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('connect')->willReturn($inner);

        $this->inRequest(static function () use ($driver, $middleware, &$enabled): void {
            (new Capture(false, false, null, 10))->attach(MainSpan::current());
            $connection = $middleware->wrap($driver)->connect([]);
            $statement = $connection->prepare('SELECT 1');
            $statement->execute();
            $connection->query('SELECT 2');
            $connection->beginTransaction();
            $connection->commit();
            $connection->beginTransaction();
            $connection->rollBack();
            $enabled = true;
            $statement->execute();
            self::assertSame(1, $connection->exec('UPDATE items SET amount = 3'));
            $enabled = false;
            $statement->execute();
        });

        self::assertSame([
            'doctrine.prepare', 'doctrine.execute', 'doctrine.query',
            'doctrine.begin', 'doctrine.commit', 'doctrine.begin', 'doctrine.rollback',
            'doctrine.execute', 'doctrine.exec', 'doctrine.execute',
        ], $operations);
        $spans = $this->exporter->getSpans();
        self::assertCount(3, $spans);
        self::assertSame('SELECT 1', $spans[0]->getAttributes()->get('db.query.text'));
        self::assertSame('UPDATE items SET amount = 3', $spans[1]->getAttributes()->get('db.query.text'));
        self::assertSame(2, $spans[2]->getAttributes()->get('traceway.db.query.count'));
        self::assertSame(2, $spans[2]->getAttributes()->get('traceway.db.query.slow_count'));
        self::assertNull($spans[2]->getAttributes()->get(DbSpanBudget::DROPPED_ATTRIBUTE));
        self::assertCount(4, $spans[2]->getEvents(), 'Only the two enabled queries produce capture and slow-query events.');
    }

    public function testSwitchReadingFromTheSameConnectionDoesNotBreakRollback(): void
    {
        $switch = $this->createStub(InstrumentationSwitchInterface::class);
        $switch->method('isActive')->willReturnCallback(static function () use (&$db): bool {
            return 1 === (int) $db->fetchOne('SELECT 1');
        });
        $config = new Configuration();
        $config->setAutoCommit(false);
        $config->setMiddlewares([new TraceableMiddleware(switch: $switch)]);
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        try {
            $db->executeStatement('CREATE TABLE orders (id INTEGER)');
            $db->commit();
            $db->executeStatement('INSERT INTO orders VALUES (1)');
            $db->rollBack();

            self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM orders'));
            self::assertSame(1, $db->getTransactionNestingLevel());
            self::assertTrue($db->getNativeConnection()->inTransaction());
        } finally {
            $db->close();
            $db = null;
        }
    }

    public function testSwitchCannotReopenAFailedConnectionBeforeTheCallerHandlesTheFailure(): void
    {
        $attempts = 0;
        $error = new \RuntimeException('Connection failed');
        $connection = $this->createStub(Connection::class);
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('connect')->willReturnCallback(static function () use (&$attempts, $error, $connection): Connection {
            if (1 === ++$attempts) {
                throw $error;
            }

            return $connection;
        });
        $switch = $this->createStub(InstrumentationSwitchInterface::class);
        $nested = null;
        $middleware = new TraceableMiddleware(switch: $switch);
        $wrapped = $middleware->wrap($driver);
        $other = $middleware->wrap($driver);
        $switch->method('isActive')->willReturnCallback(static function () use ($wrapped, $other, &$nested): bool {
            // Neither another driver nor a separate execution of this driver is a recursive retry.
            $other->connect([]);
            (new \Fiber(static fn (): Connection => $wrapped->connect([])))->start();
            try {
                $wrapped->connect([]);
            } catch (\Throwable $e) {
                $nested = $e;
            }

            return true;
        });

        try {
            $wrapped->connect([]);
            self::fail('Expected the original connection failure.');
        } catch (\RuntimeException $e) {
            self::assertSame($error, $e);
        }
        self::assertSame(3, $attempts);
        self::assertSame($error, $nested);
        $wrapped->connect([]);
        self::assertSame(4, $attempts);
    }

    public function testFailingSwitchCannotMaskADriverException(): void
    {
        $switch = $this->createStub(InstrumentationSwitchInterface::class);
        $switch->method('isActive')->willThrowException(new \LogicException('Feature service offline'));
        $middleware = new TraceableMiddleware(propagateContext: true, switch: $switch);
        $error = new \RuntimeException('Driver exception');
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('connect')->willThrowException($error);

        try {
            $middleware->wrap($driver)->connect([]);
            self::fail('Expected a driver exception.');
        } catch (\RuntimeException $e) {
            self::assertSame($error, $e);
        }
        self::assertSame([], $this->exporter->getSpans());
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

    public function testInterleavedRequestsKeepIndependentBudgetsAcrossConnections(): void
    {
        $middleware = new TraceableMiddleware(recordStatements: false, maxSpansPerTrace: 1);
        $first = $this->connect($middleware);
        $second = $this->connect($middleware);
        $request = FiberContext::wrap(function () use ($first, $second): void {
            $this->inRequest(static function () use ($first, $second): void {
                $first->exec('SELECT 1');
                \Fiber::suspend();
                $second->prepare('SELECT 2')->execute();
                \Fiber::suspend();
                $first->exec('SELECT 3');
            });
        });

        $a = new \Fiber($request);
        $b = new \Fiber($request);
        $a->start();
        $b->start();
        $a->resume();
        $b->resume();
        $a->resume();
        $b->resume();

        $spans = $this->exporter->getSpans();
        self::assertCount(4, $spans);
        self::assertNotSame($spans[0]->getTraceId(), $spans[1]->getTraceId());
        foreach ([0, 1] as $index) {
            $root = $spans[$index + 2];
            self::assertSame($root->getSpanId(), $spans[$index]->getParentSpanId());
            self::assertSame(2, $root->getAttributes()->get(DbSpanBudget::DROPPED_ATTRIBUTE));
            self::assertSame(3, $root->getAttributes()->get('traceway.db.query.count'));
        }
    }

    public function testPrepareAndConnectFailuresRespectTheSameBudgetAndPreserveTheException(): void
    {
        $middleware = new TraceableMiddleware(recordStatements: false, maxSpansPerTrace: 1);
        $failure = new \RuntimeException('driver failure');
        $inner = $this->createStub(Connection::class);
        $inner->method('prepare')->willThrowException($failure);
        $driver = $this->createStub(DriverInterface::class);
        $driver->method('connect')->willReturn($inner);
        $connection = $middleware->wrap($driver)->connect([]);
        $broken = $this->createStub(DriverInterface::class);
        $broken->method('connect')->willThrowException($failure);
        $wrapped = $middleware->wrap($broken);

        $this->inRequest(static function () use ($connection, $wrapped, $failure): void {
            $prepare = static fn () => $connection->prepare('SELECT 1');
            foreach ([$prepare, static fn () => $wrapped->connect([]), $prepare] as $operation) {
                try {
                    $operation();
                    self::fail('Expected a driver failure.');
                } catch (\RuntimeException $error) {
                    self::assertSame($failure, $error);
                }
            }
        });

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertSame(\RuntimeException::class, $spans[0]->getAttributes()->get('error.type'));
        self::assertSame(2, $spans[1]->getAttributes()->get(DbSpanBudget::DROPPED_ATTRIBUTE));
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

    public function testRepeatedExecutionReusesOnlySqlMetadataBetweenRequests(): void
    {
        $connection = $this->connect(new TraceableMiddleware(
            sanitizeStatements: true,
            diagnostics: new QueryDiagnostics(repeatThreshold: 2),
        ));
        $statement = $connection->prepare("SELECT * FROM items WHERE id = ? AND label = 'private'");
        try {
            foreach ([false, true, false] as $redacted) {
                Redaction::configure($redacted ? ['db.query.text'] : []);
                $this->inRequest(static function () use ($statement, &$weak): void {
                    $weak = \WeakReference::create(MainSpan::current());
                    $statement->execute();
                    $statement->execute();
                });
                [$first, $second, $request] = $this->exporter->getStorage()->exchangeArray([]);
                self::assertSame(2, $request->getAttributes()->get('traceway.db.query.max_repeat_count'));
                self::assertSame(1, $request->getAttributes()->get('traceway.db.query.repeated_patterns'));
                foreach ([$first, $second] as $query) {
                    self::assertSame($request->getSpanId(), $query->getParentSpanId());
                    self::assertSame(1, $query->getAttributes()->get('traceway.db.query.pattern'));
                    self::assertSame($redacted ? 'REDACTED' : 'SELECT * FROM items WHERE id = ? AND label = ?', $query->getAttributes()->get('db.query.text'));
                }
                unset($first, $second, $query, $request);
                self::assertNull($weak->get());
            }
        } finally {
            Redaction::configure([]);
        }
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

    public function testDiagnosticsGroupLiteralValuesAndPreparedQueriesEvenWithoutChildSpans(): void
    {
        $connection = $this->connect(new TraceableMiddleware(
            recordStatements: false,
            minDurationMs: 1000,
            diagnostics: new QueryDiagnostics(repeatThreshold: 3, slowQueryMs: 1000),
        ));
        $this->inRequest(static function () use ($connection): void {
            $connection->exec('SELECT name FROM secret_table WHERE id = 1 /* private */');
            $connection->exec("SELECT name FROM secret_table WHERE id = 'sensitive'");
            $connection->prepare('SELECT name FROM secret_table WHERE id = ?')->execute();
            $connection->exec('SELECT name FROM secret_table WHERE id = 9');
            $connection->exec('BEGIN');
        });
        $this->inRequest(static function () use ($connection): void {
            $connection->exec('SELECT name FROM secret_table WHERE id = 10');
        });

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertSame(1, $spans[0]->getAttributes()->get('traceway.db.query.n_plus_one_candidates'));
        self::assertSame(1, $spans[0]->getAttributes()->get('traceway.db.query.repeated_patterns'));
        self::assertSame(4, $spans[0]->getAttributes()->get('traceway.db.query.max_repeat_count'));
        self::assertCount(1, $spans[0]->getEvents());
        $event = $spans[0]->getEvents()[0];
        self::assertSame('traceway.db.query.repeated', $event->getName());
        self::assertSame([
            'db.operation.name' => 'SELECT',
            'traceway.db.query.pattern' => 1,
            'traceway.db.query.count' => 3,
            'traceway.db.query.n_plus_one_candidate' => true,
        ], $event->getAttributes()->toArray());
        self::assertCount(0, $spans[1]->getEvents());
        self::assertNull($spans[1]->getAttributes()->get('traceway.db.query.max_repeat_count'));
    }

    public function testSlowQueriesAndPatternTrackingHaveIndependentLimits(): void
    {
        $diagnostics = new QueryDiagnostics(repeatThreshold: 2, slowQueryMs: 100, maxPatterns: 1, maxEvents: 2);
        self::assertNull($diagnostics->record('SELECT 1', 'sqlite', null, 100_000_000));
        $this->inRequest(static function () use ($diagnostics): void {
            self::assertSame(1, $diagnostics->record('UPDATE items SET x = 1', 'sqlite', null, 100_000_000));
            self::assertSame(1, $diagnostics->record('UPDATE items SET x = 2', 'sqlite', null, 0));
            self::assertNull($diagnostics->record('UPDATE items SET x = 3', 'sqlite', 'other-db', 200_000_000));
            self::assertNull($diagnostics->record(str_repeat('a', 8193), 'sqlite', null, 250_000_000));
        });

        $span = $this->exporter->getSpans()[0];
        self::assertSame(3, $span->getAttributes()->get('traceway.db.query.slow_count'));
        self::assertSame(2, $span->getAttributes()->get('traceway.db.query.events_dropped'));
        self::assertSame(2, $span->getAttributes()->get('traceway.db.query.untracked'));
        self::assertNull($span->getAttributes()->get('traceway.db.query.n_plus_one_candidates'));
        self::assertCount(2, $span->getEvents());
        self::assertSame('traceway.db.query.slow', $span->getEvents()[0]->getName());
        self::assertSame(0.1, $span->getEvents()[0]->getAttributes()->get('traceway.db.query.duration'));
        self::assertFalse($span->getEvents()[1]->getAttributes()->get('traceway.db.query.n_plus_one_candidate'));
    }

    public function testPatternNumbersLinkToChildSpansAndProfilesReleaseTheirOwners(): void
    {
        $diagnostics = new QueryDiagnostics(repeatThreshold: 2, maxEvents: 0);
        $connection = $this->connect(new TraceableMiddleware(recordStatements: false, maxSpansPerTrace: 1, diagnostics: $diagnostics));
        $weak = null;
        $this->inRequest(static function () use ($connection, &$weak): void {
            $weak = \WeakReference::create(MainSpan::current());
            $connection->exec('SELECT 1');
            $connection->exec('SELECT 2');
        });
        $spans = $this->exporter->getSpans();
        self::assertSame(1, $spans[0]->getAttributes()->get('traceway.db.query.pattern'));
        self::assertSame(1, $spans[1]->getAttributes()->get('traceway.db.query.events_dropped'));
        self::assertSame(1, $spans[1]->getAttributes()->get('traceway.db.query.n_plus_one_candidates'));
        self::assertCount(0, $spans[1]->getEvents());
        unset($spans);
        $this->exporter->getStorage()->exchangeArray([]);
        gc_collect_cycles();
        self::assertNull($weak->get());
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
