<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Messenger;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\Acknowledger;
use Symfony\Component\Messenger\Handler\BatchHandlerInterface;
use Symfony\Component\Messenger\Handler\BatchHandlerTrait;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\DispatchAfterCurrentBusMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Worker;
use Traceway\OpenTelemetryBundle\Messenger\DispatchContextMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMetricsMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\BatchedMessage;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

/**
 * Runs Symfony's own worker over an in-memory queue.
 */
final class WorkerTracingTest extends TestCase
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

    public function testEachMessageOfABatchGetsItsOwnOutcome(): void
    {
        $handler = new class implements BatchHandlerInterface {
            use BatchHandlerTrait;

            public function __invoke(BatchedMessage $message, ?Acknowledger $ack = null): mixed
            {
                return $this->handle($message, $ack);
            }

            /** @param list<array{BatchedMessage, Acknowledger}> $jobs */
            private function process(array $jobs): void
            {
                Globals::tracerProvider()->getTracer('app')->spanBuilder('bulk insert')->startSpan()->end();
                foreach ($jobs as [$message, $ack]) {
                    'bad' === $message->id ? $ack->nack(new \DomainException('bad row')) : $ack->ack();
                }
            }

            private function getBatchSize(): int
            {
                return 3;
            }
        };

        $this->work([BatchedMessage::class => [$handler]], array_map(static fn (string $id): BatchedMessage => new BatchedMessage($id), ['a', 'bad', 'c']));

        $processed = $this->spans('process BatchedMessage');
        self::assertContains(\count($processed), [3, 4], 'one per message, and one for the batch on Symfony 8.2, which runs it apart');
        $failed = array_values(array_filter($processed, static fn (SpanDataInterface $span): bool => StatusCode::STATUS_ERROR === $span->getStatus()->getCode()));
        self::assertCount(1, $failed);
        self::assertSame(\DomainException::class, $failed[0]->getAttributes()->get('error.type'));

        $batch = array_values(array_filter($processed, static fn (SpanDataInterface $span): bool => null !== $span->getAttributes()->get('messaging.batch.message_count')));
        self::assertCount(1, $batch);
        self::assertSame(3, $batch[0]->getAttributes()->get('messaging.batch.message_count'));
        self::assertGreaterThanOrEqual(2, \count($batch[0]->getLinks()), 'the work of a batch leads to the messages it was done for');
        self::assertSame($batch[0]->getSpanId(), $this->spans('bulk insert')[0]->getParentSpanId());

        $counted = [];
        foreach ($this->collectMetrics()['messaging.client.consumed.messages']->data->dataPoints as $point) {
            $counted[$point->attributes->get('error.type') ?? 'ok'] = $point->value;
        }
        ksort($counted);
        self::assertSame([\DomainException::class => 1, 'ok' => 2], $counted, 'three messages, however often the worker called the bus');
        self::assertNull(Context::storage()->scope());
    }

    public function testAFailureAfterTheHandlerIsAFailureOfTheMessage(): void
    {
        $transaction = new class implements MiddlewareInterface {
            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                $stack->next()->handle($envelope, $stack);
                Globals::tracerProvider()->getTracer('app')->spanBuilder('INSERT users')->startSpan()->end();

                throw new \RuntimeException('unique violation at flush');
            }
        };

        $this->work([\stdClass::class => [static fn () => null]], [new \stdClass()], [$transaction]);

        $span = $this->spans('process stdClass')[0];
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame($span->getSpanId(), $this->spans('INSERT users')[0]->getParentSpanId());
    }

    public function testAMessageHeldBackUntilTheCurrentOneIsHandledStaysInItsTrace(): void
    {
        $bus = null;
        $handlers = [
            \stdClass::class => [static function () use (&$bus): void {
                \assert($bus instanceof MessageBus);
                $bus->dispatch(new Envelope(new BatchedMessage('later'), [new DispatchAfterCurrentBusStamp()]));
            }],
            BatchedMessage::class => [static fn () => null],
        ];

        $this->work($handlers, [new \stdClass()], [], $bus);

        $process = $this->spans('process stdClass')[0];
        $send = $this->spans('send BatchedMessage')[0];
        self::assertSame($process->getTraceId(), $send->getTraceId());
        self::assertSame($process->getSpanId(), $send->getParentSpanId());
    }

    public function testAFailingInProcessHandlerIsNoFailedSend(): void
    {
        $bus = new MessageBus([new OpenTelemetryMetricsMiddleware('test'), new HandleMessageMiddleware(new HandlersLocator([\stdClass::class => [static fn () => throw new \DomainException('no')]]))]);

        try {
            $bus->dispatch(new \stdClass());
        } catch (\Throwable) {
        }

        self::assertArrayNotHasKey('messaging.client.operation.duration', $this->collectMetrics());
    }

    /**
     * @param array<class-string, list<callable>> $handlers
     * @param list<object>                        $messages
     * @param list<MiddlewareInterface>           $applicationMiddleware
     *
     * @return list<string> what the worker told the transport
     */
    private function work(array $handlers, array $messages, array $applicationMiddleware = [], ?MessageBus &$bus = null, bool $traced = true): array
    {
        // In the order MessengerMiddlewarePass puts them.
        $bus = new MessageBus([
            ...$traced ? [new DispatchContextMiddleware()] : [],
            new DispatchAfterCurrentBusMiddleware(),
            ...$traced ? [new OpenTelemetryMiddleware('test'), new OpenTelemetryMetricsMiddleware('test')] : [],
            ...$applicationMiddleware,
            new HandleMessageMiddleware(new HandlersLocator($handlers)),
        ]);
        // InMemoryTransport hands out the same message until it is acknowledged, which a batch does later.
        $transport = new class($messages) implements ReceiverInterface {
            /** @param list<object> $messages */
            public function __construct(private array $messages)
            {
            }

            /** @var list<string> */
            public array $log = [];

            public function get(): iterable
            {
                return [] === $this->messages ? [] : [new Envelope(array_shift($this->messages))];
            }

            public function ack(Envelope $envelope): void
            {
                $this->log[] = 'ack '.json_encode($envelope->getMessage());
            }

            public function reject(Envelope $envelope): void
            {
                $this->log[] = 'reject '.json_encode($envelope->getMessage());
            }
        };

        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(\count($messages)));
        (new Worker(['async' => $transport], $bus, $dispatcher))->run(['sleep' => 0]);

        return $transport->log;
    }

    /** @return list<SpanDataInterface> */
    private function spans(string $name): array
    {
        return array_values(array_filter($this->exporter->getSpans(), static fn (SpanDataInterface $span): bool => $span->getName() === $name));
    }

    /** @param list<string> $ids */
    #[DataProvider('batchProvider')]
    public function testTheWorkerSettlesABatchAsItWouldWithoutTracing(array $ids, bool $failingTransaction): void
    {
        $outcomes = [];
        foreach ([false, true] as $traced) {
            $handler = new class implements BatchHandlerInterface {
                use BatchHandlerTrait;

                public function __invoke(BatchedMessage $message, ?Acknowledger $ack = null): mixed
                {
                    return $this->handle($message, $ack);
                }

                /** @param list<array{BatchedMessage, Acknowledger}> $jobs */
                private function process(array $jobs): void
                {
                    foreach ($jobs as [$message, $ack]) {
                        'bad' === $message->id ? $ack->nack(new \DomainException('bad row')) : $ack->ack();
                    }
                }

                private function getBatchSize(): int
                {
                    return 3;
                }
            };
            $transaction = new class($failingTransaction) implements MiddlewareInterface {
                private int $calls = 0;

                public function __construct(private readonly bool $failing)
                {
                }

                public function handle(Envelope $envelope, StackInterface $stack): Envelope
                {
                    $envelope = $stack->next()->handle($envelope, $stack);
                    if ($this->failing && 3 === ++$this->calls) {
                        throw new \RuntimeException('commit failed');
                    }

                    return $envelope;
                }
            };
            $messages = array_map(static fn (string $id): BatchedMessage => new BatchedMessage($id), $ids);
            $bus = null;
            $outcomes[] = $this->work([BatchedMessage::class => [$handler]], $messages, [$transaction], $bus, $traced);
        }

        self::assertNotSame([], $outcomes[0]);
        self::assertSame($outcomes[0], $outcomes[1]);
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function batchProvider(): iterable
    {
        yield 'good' => [['a', 'b', 'c'], false];
        yield 'first is bad' => [['bad', 'b', 'c'], false];
        yield 'the one that fills the batch is bad' => [['a', 'b', 'bad'], false];
        yield 'its transaction fails' => [['a', 'b', 'c'], true];
    }
}
