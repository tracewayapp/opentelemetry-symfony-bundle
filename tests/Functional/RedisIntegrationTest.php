<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Functional;

use Composer\InstalledVersions;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Sdk;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Connection\ConnectionInterface;
use Predis\Connection\Parameters;
use Predis\Response\Error;
use Symfony\Component\Console\Tester\CommandTester;
use Traceway\OpenTelemetryBundle\Command\DebugInstrumentationCommand;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Redis\NativeRedisHooks;
use Traceway\OpenTelemetryBundle\Redis\RedisTelemetry;
use Traceway\OpenTelemetryBundle\Redis\TraceablePredisClient;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\RedisTestBundle;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class RedisIntegrationTest extends TestCase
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

    public function testCompiledPredisServicePreservesResultsAndRawErrors(): void
    {
        $kernel = new OpenTelemetryTestKernel(['traces' => ['redis' => ['clients' => ['test.redis.alias']]]], [new RedisTestBundle()]);
        $kernel->boot();
        $container = $kernel->getContainer();
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('getParameters')->willReturn(new Parameters());
        $connection->method('executeCommand')->willReturn('before-parent', 'private-value', new Error('ERR private-key'));
        $container->set('test.redis.connection', $connection);
        $client = $container->get('test.redis.alias');
        self::assertInstanceOf(TraceablePredisClient::class, $client);
        self::assertSame('before-parent', $client->get('private-key'));
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            self::assertSame(Client::class, $container->get('test.redis.other')::class);
            self::assertSame('private-value', $client->get('private-key'));
            self::assertSame('ERR private-key', $client->executeRaw(['CUSTOM_PRIVATE', 'private-key'], $error));
            self::assertTrue($error);
            self::assertSame($parent, Span::getCurrent());
            $report = new CommandTester($container->get(DebugInstrumentationCommand::class));
            $report->execute(['--format' => 'json']);
            $counts = json_decode($report->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['details'];
            self::assertSame(1, $counts['traces.redis.predis']);
            self::assertSame(0, $counts['traces.redis.native']);
        } finally {
            $scope->detach();
            $parent->end();
            $kernel->shutdown();
        }

        self::assertCount(3, $this->exporter->getSpans());
        [$get, $raw] = $this->exporter->getSpans();
        self::assertSame('GET', $get->getName());
        self::assertSame(SpanKind::KIND_CLIENT, $get->getKind());
        self::assertSame($parent->getContext()->getSpanId(), $get->getParentSpanId());
        self::assertSame(['db.system.name' => 'redis', 'db.operation.name' => 'GET'], $get->getAttributes()->toArray());
        self::assertSame('_OTHER', $raw->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $raw->getStatus()->getCode());
        self::assertSame('', $raw->getStatus()->getDescription());
        self::assertSame(['db.system.name' => 'redis', 'db.operation.name' => '_OTHER', 'error.type' => 'redis.error'], $raw->getAttributes()->toArray());
    }

    public function testPredisExceptionIsRethrownWithoutExposingKeysOrAddresses(): void
    {
        $exception = new \RuntimeException('private.example customer-key');
        $connection = $this->createStub(ConnectionInterface::class);
        $connection->method('getParameters')->willReturn(new Parameters());
        $connection->method('executeCommand')->willThrowException($exception);
        $client = new TraceablePredisClient($connection);
        $client->setTracewayTelemetry(new RedisTelemetry('test'));
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('job')->startSpan();
        $scope = $parent->activate();
        try {
            foreach ([static fn () => $client->get('customer-key'), static fn () => $client->executeRaw(['GET', 'customer-key'])] as $call) {
                try {
                    $call();
                    self::fail('Expected the original exception.');
                } catch (\RuntimeException $caught) {
                    self::assertSame($exception, $caught);
                    self::assertSame($parent, Span::getCurrent());
                }
            }
        } finally {
            $scope->detach();
            $parent->end();
        }
        $spans = $this->exporter->getSpans();
        self::assertCount(3, $spans);
        foreach ([$spans[0], $spans[1]] as $span) {
            self::assertSame(\RuntimeException::class, $span->getAttributes()->get('error.type'));
            self::assertSame('', $span->getStatus()->getDescription());
            self::assertCount(0, $span->getEvents());
        }
    }

    public function testMissingAndDroppedParentsSkipRedisSpans(): void
    {
        $trace = new RedisTelemetry('test');
        self::assertNull($trace->start('GET'));
        $scope = Span::wrap(SpanContext::create(str_repeat('1', 32), str_repeat('2', 16), 0))->activate();
        try {
            self::assertNull($trace->start('SET'));
        } finally {
            $scope->detach();
        }

        self::assertSame([], $this->exporter->getSpans());
    }

    public function testRedisInstrumentationFailuresDoNotLeakScopesAcrossWorkerResets(): void
    {
        $trace = new RedisTelemetry('test');
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            $command = $this->createStub(CommandInterface::class);
            $command->method('getId')->willThrowException(new \RuntimeException('private command failure'));
            self::assertNull($trace->start($command));

            $broken = $this->createMock(SpanInterface::class);
            $broken->expects(self::once())->method('setAttribute')->willThrowException(new \RuntimeException('status failure'));
            $broken->expects(self::once())->method('end')->willThrowException(new \RuntimeException('export failure'));
            $open = OpenSpan::activate($trace, $broken, Context::getCurrent());
            RedisTelemetry::finish($open, new \RuntimeException('private command failure'));
            self::assertSame($parent, Span::getCurrent());

            self::assertNotNull($trace->start('GET'));
            $trace->reset();
            $trace->reset();
            self::assertSame($parent, Span::getCurrent());
            RedisTelemetry::finish($trace->start('SET'), null);
        } finally {
            $scope->detach();
            $parent->end();
        }

        self::assertSame(['GET', 'SET', 'request'], array_map(static fn ($span) => $span->getName(), $this->exporter->getSpans()));
    }

    public function testClusterHooksPreserveClientErrorsAndSkipUnparentedCalls(): void
    {
        if (!NativeRedisHooks::available() || !class_exists(\RedisCluster::class)) {
            self::markTestSkipped('Requires PHP 8.2+, ext-redis and ext-opentelemetry.');
        }

        // Exercise the real OpenTelemetry method hooks without opening any sockets.
        $client = new class extends \RedisCluster {
            public ?string $error = null;
            public bool $unavailable = false;

            public function __construct()
            {
            }

            public function get($key): mixed
            {
                return false;
            }

            public function getLastError(): ?string
            {
                if ($this->unavailable) {
                    throw new \RuntimeException('unavailable');
                }

                return $this->error;
            }
        };
        $trace = new RedisTelemetry('test');
        $hooks = new NativeRedisHooks($trace);
        $hooks->configure($client);
        $hooks->configure($client);
        self::assertFalse($client->get('outside-parent'));

        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            $client->error = 'WRONGTYPE private server response';
            self::assertFalse($client->get('private-key'));
            self::assertSame('WRONGTYPE private server response', $client->getLastError());
            $client->error = null;
            self::assertFalse($client->get('missing'));
            $hooks->reset();
            $trace->reset();
            $client->unavailable = true;
            self::assertFalse($client->get('missing'));
            self::assertSame($parent, Span::getCurrent());
        } finally {
            $scope->detach();
            $parent->end();
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(4, $spans);
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertSame('redis.error', $spans[0]->getAttributes()->get('error.type'));
        self::assertSame('', $spans[0]->getStatus()->getDescription());
        self::assertSame(StatusCode::STATUS_UNSET, $spans[1]->getStatus()->getCode());
        self::assertSame(StatusCode::STATUS_UNSET, $spans[2]->getStatus()->getCode());
    }

    public function testNativeHooksOnlyObserveConfiguredClientsAndReleaseThem(): void
    {
        if (!NativeRedisHooks::available()) {
            self::markTestSkipped('Requires PHP 8.2+, ext-redis and ext-opentelemetry.');
        }
        $kernel = new OpenTelemetryTestKernel(['traces' => ['redis' => ['clients' => ['test.redis.native']]]], [new RedisTestBundle()]);
        $kernel->boot();
        $container = $kernel->getContainer();
        $client = $container->get('test.redis.native');
        $weak = \WeakReference::create($client);
        $report = new CommandTester($container->get(DebugInstrumentationCommand::class));
        $report->execute(['--format' => 'json']);
        self::assertSame(1, json_decode($report->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['details']['traces.redis.native']);
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            foreach ([$client, new \Redis(), $client] as $redis) {
                try {
                    $redis->get('private-key');
                    self::fail('No Redis connection was opened.');
                } catch (\RedisException $exception) {
                    self::assertSame($parent, Span::getCurrent());
                }
                unset($exception);
            }
        } finally {
            $scope->detach();
            $parent->end();
            $kernel->shutdown();
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(3, $spans);
        self::assertSame('GET', $spans[0]->getName());
        self::assertSame(\RedisException::class, $spans[1]->getAttributes()->get('error.type'));
        self::assertSame('', $spans[1]->getStatus()->getDescription());
        unset($kernel, $container, $client, $redis, $report);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    public function testExistingRedisAutoInstrumentationTakesPrecedence(): void
    {
        if (!\function_exists('OpenTelemetry\\Instrumentation\\hook') || Sdk::isInstrumentationDisabled('redis')) {
            self::markTestSkipped('Requires ext-opentelemetry and active Redis auto-instrumentation.');
        }

        $original = InstalledVersions::getAllRawData()[0];
        $installed = $original;
        $installed['versions']['mismatch/opentelemetry-auto-redis'] = ['dev_requirement' => false];
        InstalledVersions::reload($installed);
        try {
            self::assertTrue(NativeRedisHooks::managedByContrib());
            self::assertFalse(NativeRedisHooks::available());
            $kernel = new OpenTelemetryTestKernel(['traces' => ['redis' => true]], [new RedisTestBundle()]);
            $kernel->boot();
            self::assertSame(Client::class, $kernel->getContainer()->get('test.redis.other')::class);
        } finally {
            InstalledVersions::reload($original);
            if (isset($kernel)) {
                $kernel->shutdown();
            }
        }
    }
}
