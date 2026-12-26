<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Messenger;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Messenger\Transport\Serialization\StampHeaderMapperInterface;
use Symfony\Component\Process\Messenger\RunProcessMessage;
use Symfony\Component\Process\Process;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextHeaderMapper;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextStamp;
use Traceway\OpenTelemetryBundle\Messenger\TraceStamp;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class OpenTelemetryMiddlewareTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    public function testInteropHeadersKeepTimestampSeparateFromW3cContext(): void
    {
        if (!interface_exists(StampHeaderMapperInterface::class)) {
            self::markTestSkipped('InteropSerializer requires Symfony 8.2');
        }

        $mapper = new TraceContextHeaderMapper();
        $headers = ['traceparent' => '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01'];
        $envelope = new Envelope(new \stdClass(), [new TraceContextStamp($headers, 1234.5)]);
        $mapped = $mapper->toHeaders($envelope);
        self::assertSame($headers + ['traceway-sent-at' => '1234.5'], $mapped);
        $stamp = $mapper->toStamps($mapped)[0];
        self::assertSame($headers, $stamp->getHeaders());
        self::assertSame(1234.5, $stamp->getSentAt());
        self::assertNull($mapper->toStamps($headers)[0]->getSentAt());
        self::assertSame([], $mapper->toStamps(['traceway-sent-at' => '123']));
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testDispatchCreatesProducerSpan(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass());

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('send stdClass', $spans[0]->getName());
        self::assertSame(SpanKind::KIND_PRODUCER, $spans[0]->getKind());
        self::assertSame(StatusCode::STATUS_UNSET, $spans[0]->getStatus()->getCode());

        $attributes = $spans[0]->getAttributes()->toArray();
        self::assertSame('symfony_messenger', $attributes['messaging.system.name']);
        self::assertSame('send', $attributes['messaging.operation.type']);
        self::assertSame(\stdClass::class, $attributes['messaging.message.class']);
    }

    public function testDispatchInjectsTraceContextStamp(): void
    {
        $tracer = Globals::tracerProvider()->getTracer('test');
        $span = $tracer->spanBuilder('dispatch')->startSpan();
        $scope = $span->activate();

        try {
            $middleware = new OpenTelemetryMiddleware('test');
            $envelope = new Envelope(new \stdClass());

            $stack = new StackMiddleware();
            $result = $middleware->handle($envelope, $stack);

            $stamp = $result->last(TraceContextStamp::class);
            self::assertInstanceOf(TraceContextStamp::class, $stamp);
            self::assertNotEmpty($stamp->getHeaders());
        } finally {
            $span->end();
            $scope->detach();
        }
    }

    public function testDispatchDoesNotOverwriteExistingStamp(): void
    {
        $existingHeaders = ['traceparent' => '00-existing-trace-01'];
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new TraceContextStamp($existingHeaders)]);

        $stack = new StackMiddleware();
        $result = $middleware->handle($envelope, $stack);

        $stamp = $result->last(TraceContextStamp::class);
        self::assertSame($existingHeaders, $stamp->getHeaders());
    }

    public function testDispatchRecordsExceptionOnFailure(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass());

        $failingMiddleware = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, \Symfony\Component\Messenger\Middleware\StackInterface $stack): Envelope
            {
                throw new \RuntimeException('dispatch failed');
            }
        };

        $stack = new StackMiddleware([$middleware, $failingMiddleware]);

        try {
            $middleware->handle($envelope, $stack);
            self::fail('Expected exception');
        } catch (\RuntimeException) {
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame(SpanKind::KIND_PRODUCER, $spans[0]->getKind());
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertSame('dispatch failed', $spans[0]->getStatus()->getDescription());
    }

    public function testConsumeCreatesSpan(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('sync')]);

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertStringContainsString('process', $spans[0]->getName());
        self::assertSame(SpanKind::KIND_CONSUMER, $spans[0]->getKind());
        self::assertSame(StatusCode::STATUS_UNSET, $spans[0]->getStatus()->getCode());
    }

    public function testConsumeSpanHasMessagingAttributes(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('async')]);

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();

        self::assertSame('symfony_messenger', $attributes['messaging.system.name']);
        self::assertSame('process', $attributes['messaging.operation.type']);
        self::assertSame(\stdClass::class, $attributes['messaging.message.class']);
        self::assertSame('async', $attributes['messaging.destination.name']);
    }

    public function testConsumeRecordsException(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('sync')]);

        $failingMiddleware = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, \Symfony\Component\Messenger\Middleware\StackInterface $stack): Envelope
            {
                throw new \RuntimeException('handler failed');
            }
        };

        $stack = new StackMiddleware([$middleware, $failingMiddleware]);

        try {
            $middleware->handle($envelope, $stack);
            self::fail('Expected exception');
        } catch (\RuntimeException) {
        }

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertSame('handler failed', $spans[0]->getStatus()->getDescription());
    }

    public function testExcludedMessageSkipsDispatchSpan(): void
    {
        $middleware = new OpenTelemetryMiddleware('test', excludedMessages: [\stdClass::class]);

        $middleware->handle(new Envelope(new \stdClass()), new StackMiddleware());

        self::assertCount(0, $this->exporter->getSpans());
    }

    public function testExcludedMessageSkipsConsumeSpan(): void
    {
        $middleware = new OpenTelemetryMiddleware('test', rootSpans: true, excludedMessages: [\stdClass::class]);

        $middleware->handle(new Envelope(new \stdClass(), [new ReceivedStamp('async')]), new StackMiddleware());

        self::assertCount(0, $this->exporter->getSpans());
    }

    public function testExcludedMessageMatchesParentClassesAndInterfaces(): void
    {
        $middleware = new OpenTelemetryMiddleware('test', excludedMessages: [\Countable::class]);

        $middleware->handle(new Envelope(new \ArrayObject()), new StackMiddleware());
        self::assertCount(0, $this->exporter->getSpans());

        $middleware->handle(new Envelope(new \stdClass()), new StackMiddleware());
        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testScheduledStampSkipsConsumeSpan(): void
    {
        $middleware = new OpenTelemetryMiddleware(
            'test',
            rootSpans: false,
            excludeScheduledMessages: true,
        );

        $envelope = new Envelope(new \stdClass(), [
            new ReceivedStamp('scheduler_default'),
            new ScheduledStamp($this->buildScheduledMessageContext()),
        ]);
        $middleware->handle($envelope, new StackMiddleware());

        self::assertCount(0, $this->exporter->getSpans());
    }

    public function testScheduledMessageRedispatchedToAnotherTransportIsTracedAsAnyOther(): void
    {
        $middleware = new OpenTelemetryMiddleware('test', excludeScheduledMessages: true);
        $stamp = new ScheduledStamp($this->buildScheduledMessageContext());

        $sent = $middleware->handle(new Envelope(new \stdClass(), [$stamp]), new StackMiddleware());
        self::assertNotNull($sent->last(TraceContextStamp::class), 'or the worker could not continue the trace');

        $middleware->handle($sent->with(new ReceivedStamp('async')), new StackMiddleware());

        [$producer, $consumer] = $this->exporter->getSpans();
        self::assertSame($producer->getSpanId(), $consumer->getParentSpanId());
    }

    public function testScheduledStampIgnoredWhenFlagDisabled(): void
    {
        $middleware = new OpenTelemetryMiddleware(
            'test',
            rootSpans: false,
            excludeScheduledMessages: false,
        );

        $envelope = new Envelope(new \stdClass(), [
            new ReceivedStamp('scheduler_default'),
            new ScheduledStamp($this->buildScheduledMessageContext()),
        ]);
        $middleware->handle($envelope, new StackMiddleware());

        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testFlagDoesNotAffectNonScheduledEnvelopes(): void
    {
        $middleware = new OpenTelemetryMiddleware(
            'test',
            rootSpans: false,
            excludeScheduledMessages: true,
        );

        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('async')]);
        $middleware->handle($envelope, new StackMiddleware());

        self::assertCount(1, $this->exporter->getSpans());
    }

    private function buildScheduledMessageContext(): MessageContext
    {
        return new MessageContext(
            name: 'default',
            id: 'msg-1',
            trigger: new PeriodicalTrigger(300),
            triggeredAt: new \DateTimeImmutable('2026-05-12T19:00:00+00:00'),
        );
    }

    public function testRootSpansCreatesDetachedTrace(): void
    {
        $middleware = new OpenTelemetryMiddleware('test', rootSpans: true);

        $headers = ['traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01'];
        $envelope = new Envelope(new \stdClass(), [
            new ReceivedStamp('sync'),
            new TraceContextStamp($headers),
        ]);

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);

        // With rootSpans=true, the span should NOT have the parent from the stamp
        self::assertNotSame(str_repeat('a', 32), $spans[0]->getContext()->getTraceId());
    }

    public function testNonRootSpansLinksToParentTrace(): void
    {
        $middleware = new OpenTelemetryMiddleware('test', rootSpans: false);

        $traceId = str_repeat('a', 32);
        $spanId = str_repeat('b', 16);
        $headers = ['traceparent' => "00-{$traceId}-{$spanId}-01"];
        $envelope = new Envelope(new \stdClass(), [
            new ReceivedStamp('sync'),
            new TraceContextStamp($headers),
        ]);

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);

        // With rootSpans=false, the span should be a child of the propagated trace
        self::assertSame($traceId, $spans[0]->getContext()->getTraceId());
        self::assertSame($spanId, $spans[0]->getParentSpanId());
    }

    public function testResolveSpanNameUsesShortClassName(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('sync')]);

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        self::assertSame('process stdClass', $spans[0]->getName());
    }

    public function testConsumedByWorkerStampTriggersConsumeSpan(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new ConsumedByWorkerStamp()]);

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertStringContainsString('process', $spans[0]->getName());
        self::assertSame(SpanKind::KIND_CONSUMER, $spans[0]->getKind());
    }

    public function testResetClearsTracerCache(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass());

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $middleware->reset();

        $envelope2 = new Envelope(new \stdClass());
        $stack2 = new StackMiddleware();
        $middleware->handle($envelope2, $stack2);

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
    }

    public function testConsumeWithoutReceivedStampOmitsDestination(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new ConsumedByWorkerStamp()]);

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();
        self::assertArrayNotHasKey('messaging.destination.name', $attributes);
    }

    public function testConsumeWithEmptyTraceContextStamp(): void
    {
        $middleware = new OpenTelemetryMiddleware('test', rootSpans: false);
        $envelope = new Envelope(new \stdClass(), [
            new ReceivedStamp('sync'),
            new TraceContextStamp([]),
        ]);

        $stack = new StackMiddleware();
        $middleware->handle($envelope, $stack);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame(StatusCode::STATUS_UNSET, $spans[0]->getStatus()->getCode());
    }

    public function testDispatchSetsRequiredOperationName(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $middleware->handle(new Envelope(new \stdClass()), new StackMiddleware());

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame('send', $attributes['messaging.operation.name']);
    }

    public function testDispatchSetsDestinationFromSentStamp(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [
            new \Symfony\Component\Messenger\Stamp\SentStamp(\stdClass::class, 'async'),
        ]);

        $middleware->handle($envelope, new StackMiddleware());

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame('async', $attributes['messaging.destination.name']);
    }

    public function testConsumeSetsRequiredOperationName(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('async')]);
        $middleware->handle($envelope, new StackMiddleware());

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame('process', $attributes['messaging.operation.name']);
    }

    public function testRootSpansModeLinksProducerContext(): void
    {
        $headers = ['traceparent' => '00-0af7651916cd43dd8448eb211c80319c-b7ad6b7169203331-01'];
        $middleware = new OpenTelemetryMiddleware('test', rootSpans: true);
        $envelope = new Envelope(new \stdClass(), [
            new ReceivedStamp('async'),
            new TraceContextStamp($headers),
        ]);

        $middleware->handle($envelope, new StackMiddleware());

        $span = $this->exporter->getSpans()[0];
        self::assertSame('0000000000000000', $span->getParentSpanId(), 'root span must have no parent');

        $links = $span->getLinks();
        self::assertCount(1, $links);
        self::assertSame('0af7651916cd43dd8448eb211c80319c', $links[0]->getSpanContext()->getTraceId());
        self::assertSame('b7ad6b7169203331', $links[0]->getSpanContext()->getSpanId());
    }

    public function testConsumeFailureSetsErrorType(): void
    {
        $middleware = new OpenTelemetryMiddleware('test');
        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('async')]);

        $failing = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, \Symfony\Component\Messenger\Middleware\StackInterface $stack): Envelope
            {
                throw new \RuntimeException('handler failed');
            }
        };

        try {
            $middleware->handle($envelope, new StackMiddleware([$middleware, $failing]));
            self::fail('Expected RuntimeException');
        } catch (\RuntimeException) {
        }

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame(\RuntimeException::class, $attributes['error.type']);
    }

    public function testTraceStampOverridesNameAndStrategyForOneMessage(): void
    {
        $producer = ['traceparent' => '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01'];
        $received = static fn (TraceStamp $stamp): Envelope => new Envelope(new \stdClass(), [new ReceivedStamp('async'), new TraceContextStamp($producer), $stamp]);

        (new OpenTelemetryMiddleware('test'))->handle($received(new TraceStamp('nightly import', TraceStamp::LINK)), new StackMiddleware());
        (new OpenTelemetryMiddleware('test', rootSpans: true))->handle($received(new TraceStamp(strategy: TraceStamp::CONTINUE)), new StackMiddleware());

        [$linked, $continued] = $this->exporter->getSpans();
        self::assertSame('process nightly import', $linked->getName());
        self::assertNotSame(str_repeat('a', 32), $linked->getTraceId());
        self::assertSame(str_repeat('a', 32), $linked->getLinks()[0]->getSpanContext()->getTraceId());
        self::assertSame(str_repeat('b', 16), $continued->getParentSpanId());
    }

    public function testTraceStampRejectsAnUnknownStrategy(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new TraceStamp(strategy: 'root');
    }

    #[DataProvider('commandMessageProvider')]
    public function testCommandLinesOfFailedMessagesAreRedacted(object $message, string $error): void
    {
        $failing = $this->createStub(MiddlewareInterface::class);
        $failing->method('handle')->willThrowException(new \RuntimeException($error));

        try {
            $middleware = new OpenTelemetryMiddleware('test');
            $middleware->handle(new Envelope($message, [new ReceivedStamp('async')]), new StackMiddleware([$middleware, $failing]));
            self::fail('The exception goes on.');
        } catch (\RuntimeException $e) {
            self::assertSame($error, $e->getMessage());
        }

        $span = $this->exporter->getSpans()[0];
        self::assertStringNotContainsString('S3cr3t', $span->getStatus()->getDescription());
        self::assertStringNotContainsString('S3cr3t', json_encode($span->getEvents()[0]->getAttributes()->toArray(), \JSON_THROW_ON_ERROR));
    }

    /**
     * @return iterable<string, array{object, string}>
     */
    public static function commandMessageProvider(): iterable
    {
        $line = 'app:sync --api-key=S3cr3t';
        yield 'command' => [new RunCommandMessage($line), 'Command "'.$line.'" exited with code "1".'];
        $command = ['sync', '--api-key=S3cr3t'];
        yield 'process' => [new RunProcessMessage($command), 'The command "'.(new Process($command))->getCommandLine().'" failed.'];
    }

    public function testAForwardedScheduleTakesItsTraceAlong(): void
    {
        if (!class_exists(RedispatchStamp::class)) {
            self::markTestSkipped('Symfony 8.2 forwards what a schedule redispatches.');
        }

        $context = new MessageContext('main', 'id', new PeriodicalTrigger(60), new \DateTimeImmutable());
        $envelope = new Envelope(new \stdClass(), [new ReceivedStamp('scheduler_main'), new ScheduledStamp($context), new RedispatchStamp()]);
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('redispatch Report')->startSpan();
        $scope = $span->activate();
        $sent = (new OpenTelemetryMiddleware('test', excludeScheduledMessages: true))->handle($envelope, new StackMiddleware());
        $scope->detach();

        self::assertStringContainsString($span->getContext()->getTraceId(), $sent->last(TraceContextStamp::class)?->getHeaders()['traceparent'] ?? '');
    }
}
