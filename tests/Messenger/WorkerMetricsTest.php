<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Messenger;

use Monolog\Handler\TestHandler;
use Monolog\Logger;
use OpenTelemetry\API\Globals;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Metrics\Data\Temporality;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageRetriedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\AckStamp;
use Symfony\Component\Messenger\Stamp\NoAutoAckStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;
use Symfony\Component\Messenger\Transport\Serialization\StampHeaderMapperInterface;
use Symfony\Component\Messenger\Worker;
use Traceway\OpenTelemetryBundle\Messenger\FailedMessageContext;
use Traceway\OpenTelemetryBundle\Messenger\FailureSenderLocator;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMetricsMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextHeaderMapper;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextStamp;
use Traceway\OpenTelemetryBundle\Messenger\WorkerMetrics;
use Traceway\OpenTelemetryBundle\Monolog\OtelLogHandler;
use Traceway\OpenTelemetryBundle\Monolog\TraceContextProcessor;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class WorkerMetricsTest extends TestCase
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

    public function testRetryAndFinalFailureCorrelateToTheirOwnConsumerSpans(): void
    {
        $logs = new TestHandler();
        $logger = new Logger('messenger', [$logs, new OtelLogHandler()], [new TraceContextProcessor()]);
        $metrics = new WorkerMetrics();
        $queue = new InMemoryTransport();
        $failed = new InMemoryTransport();
        $events = new EventDispatcher();
        $events->addSubscriber($metrics);
        $events->addSubscriber(new SendFailedMessageForRetryListener(
            new ServiceLocator(['async' => static fn () => $queue]),
            new ServiceLocator(['async' => static fn () => new MultiplierRetryStrategy(1, 0)]),
            $logger,
            $events,
        ));
        $events->addSubscriber(new SendFailedMessageToFailureTransportListener(
            new FailureSenderLocator(new ServiceLocator(['async' => static fn () => $failed]), $metrics),
        ));
        $events->addSubscriber(new FailedMessageContext());
        $events->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $bus = new MessageBus([
            new OpenTelemetryMiddleware('test'),
            new OpenTelemetryMetricsMiddleware(worker: $metrics),
            new HandleMessageMiddleware(new HandlersLocator([
                \stdClass::class => [static fn () => throw new \DomainException('bad message')],
            ])),
        ]);
        $queue->send(new Envelope(new \stdClass(), [new TraceContextStamp([], microtime(true) - 1)]));
        (new Worker(['async' => $queue], $bus, $events))->run(['sleep' => 0]);

        self::assertCount(1, $failed->getSent());
        $points = $this->collectMetrics();
        foreach (['failed' => 2, 'retried' => 1, 'dead_lettered' => 1, 'in_flight' => 0] as $name => $value) {
            $point = [...$points['traceway.messaging.messages.'.$name]->data->dataPoints][0];
            self::assertSame($value, $point->value, $name);
            self::assertSame(['messaging.destination.name' => 'async'], $point->attributes->toArray());
        }
        self::assertSame(2, [...$points['traceway.messaging.queue.duration']->data->dataPoints][0]->count);
        self::assertSame(0, [...$points['traceway.messaging.consumers.active']->data->dataPoints][0]->value);
        self::assertGreaterThan(0, [...$points['traceway.messaging.worker.memory']->data->dataPoints][0]->value);

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertCount(2, $logs->getRecords());
        self::assertCount(2, $this->logExporter->getStorage());
        foreach ($spans as $index => $span) {
            $record = $logs->getRecords()[$index];
            self::assertSame($span->getTraceId(), $record->extra['trace_id']);
            self::assertSame($span->getSpanId(), $record->extra['span_id']);
            $exported = $this->logExporter->getStorage()[$index]->getSpanContext();
            self::assertSame($span->getTraceId(), $exported->getTraceId());
            self::assertSame($span->getSpanId(), $exported->getSpanId());
            self::assertNull(FailedMessageContext::forException($record->context['exception']));
        }
        self::assertNull(Context::storage()->scope());
        $logger->info('Ready for the next message');
        self::assertArrayNotHasKey('trace_id', $logs->getRecords()[2]->extra);

        // A buffer can flush after the failure event. A later log that reuses
        // the exception must not inherit the earlier consumer's identifiers.
        $buffered = $logs->getRecords()[0];
        $export = new OtelLogHandler();
        $export->handle($buffered);
        self::assertSame($spans[0]->getSpanId(), $this->logExporter->getStorage()[3]->getSpanContext()->getSpanId());
        $export->handle($buffered->with(extra: $logs->getRecords()[1]->extra));
        self::assertFalse($this->logExporter->getStorage()[4]->getSpanContext()->isValid());
        $logger->warning('Separate error report', $buffered->context);
        self::assertArrayNotHasKey('trace_id', $logs->getRecords()[3]->extra);
    }

    public function testInterruptedFailureListenerCannotKeepTheContextActive(): void
    {
        $error = new \DomainException('bad order');
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('process order')->startSpan();
        FailedMessageContext::remember($error, $span);
        $span->end();
        self::assertNull(FailedMessageContext::forException($error));

        $subscriber = new FailedMessageContext();
        $event = new WorkerMessageFailedEvent(new Envelope(new \stdClass()), 'async', $error);
        $subscriber->open($event);
        self::assertNotNull(FailedMessageContext::forException($error));
        unset($event);
        self::assertNull(FailedMessageContext::forException($error));
        $reference = \WeakReference::create($error);
        unset($error);
        self::assertNull($reference->get());
    }

    public function testMetricsOnlyProducerAndDeferredAcknowledgement(): void
    {
        $middleware = new OpenTelemetryMetricsMiddleware(worker: new WorkerMetrics());
        $bus = new MessageBus([$middleware]);
        $sent = $bus->dispatch(new \stdClass());
        self::assertSame([], $sent->last(TraceContextStamp::class)->getHeaders());
        $delivery = $bus->dispatch($sent, [
            new ReceivedStamp('async'),
            new AckStamp(static fn () => null),
            new NoAutoAckStamp(new HandlerDescriptor(static fn () => null)),
        ]);
        $middleware->reset();

        $points = $this->collectMetrics();
        self::assertSame(1, [...$points['traceway.messaging.messages.in_flight']->data->dataPoints][0]->value);
        $queue = [...$points['traceway.messaging.queue.duration']->data->dataPoints][0];
        self::assertSame(1, $queue->count);
        self::assertGreaterThanOrEqual(0, $queue->sum);
        self::assertSame(['messaging.destination.name' => 'async'], $queue->attributes->toArray());

        $delivery->last(AckStamp::class)->ack($delivery);
        $delivery->last(AckStamp::class)->ack($delivery);
        $points = $this->collectMetrics();
        $inFlight = $points['traceway.messaging.messages.in_flight']->data;
        self::assertSame(Temporality::DELTA === $inFlight->temporality ? -1 : 0, [...$inFlight->dataPoints][0]->value);
        self::assertSame(1, [...$points['messaging.client.consumed.messages']->data->dataPoints][0]->value);
        self::assertSame([], $this->exporter->getSpans());
    }

    public function testEmptyMissingAndFutureTimestampsDoNotProduceQueueDelay(): void
    {
        $bus = new MessageBus([new OpenTelemetryMetricsMiddleware(worker: new WorkerMetrics())]);
        foreach ([null, 0.0, -2.0, \INF, \NAN, microtime(true) + 60] as $sentAt) {
            $bus->dispatch(new \stdClass(), [new ReceivedStamp('async'), new TraceContextStamp([], $sentAt)]);
        }
        $bus->dispatch(new \stdClass(), [new ReceivedStamp('async')]);
        self::assertArrayNotHasKey('traceway.messaging.queue.duration', $this->collectMetrics());
    }

    public function testExcludedReceiverProducesNoWorkerMetrics(): void
    {
        $metrics = new WorkerMetrics(excludedQueues: ['ignored']);
        $bus = new MessageBus([new OpenTelemetryMetricsMiddleware(excludedQueues: ['ignored'], worker: $metrics)]);
        $worker = new Worker(['ignored' => new InMemoryTransport()], $bus);
        $metrics->onStart(new WorkerStartedEvent($worker));
        $delivery = $bus->dispatch(new \stdClass(), [new ReceivedStamp('ignored'), new TraceContextStamp([], microtime(true))]);
        $metrics->onFailed(new WorkerMessageFailedEvent($delivery, 'ignored', new \Exception()));
        $metrics->onRetried(new WorkerMessageRetriedEvent($delivery, 'ignored'));
        $metrics->deadLettered('ignored');
        $metrics->onRunning(new WorkerRunningEvent($worker, false));
        $metrics->onStop(new WorkerStoppedEvent($worker));
        self::assertSame([], $this->collectMetrics());
    }

    public function testActiveConsumersBalanceOnStopAndWorkerDisposal(): void
    {
        $metrics = new WorkerMetrics();
        $first = new Worker(['async' => new InMemoryTransport()], new MessageBus());
        $second = new Worker(['async' => new InMemoryTransport()], new MessageBus());
        $metrics->onStart(new WorkerStartedEvent($first));
        $metrics->onStart(new WorkerStartedEvent($first));
        $metrics->onStart(new WorkerStartedEvent($second));
        self::assertSame(2, [...$this->collectMetrics()['traceway.messaging.consumers.active']->data->dataPoints][0]->value);
        $metrics->onStop(new WorkerStoppedEvent($first));
        $metrics->onStop(new WorkerStoppedEvent($first));
        unset($second);
        gc_collect_cycles();
        $consumers = $this->collectMetrics()['traceway.messaging.consumers.active']->data;
        self::assertSame(Temporality::DELTA === $consumers->temporality ? -2 : 0, [...$consumers->dataPoints][0]->value);
    }

    public function testFailureTransportThatThrowsDoesNotCountAsDelivery(): void
    {
        $sender = new class implements SenderInterface {
            public function send(Envelope $envelope): Envelope
            {
                throw new \RuntimeException('unavailable');
            }
        };
        $listener = new SendFailedMessageToFailureTransportListener(new FailureSenderLocator(
            new ServiceLocator(['async' => static fn () => $sender]),
            new WorkerMetrics(),
        ));
        $envelope = new Envelope(new \stdClass());
        $listener->onMessageFailed(new WorkerMessageFailedEvent($envelope, 'unconfigured', new \Exception()));
        $retry = new WorkerMessageFailedEvent($envelope, 'async', new \Exception());
        $retry->setForRetry();
        $listener->onMessageFailed($retry);
        try {
            $listener->onMessageFailed(new WorkerMessageFailedEvent($envelope, 'async', new \Exception()));
            self::fail('The transport failure should reach Messenger.');
        } catch (\RuntimeException $error) {
            self::assertSame('unavailable', $error->getMessage());
        }

        self::assertArrayNotHasKey('traceway.messaging.messages.dead_lettered', $this->collectMetrics());
    }

    public function testInteropMapperCanCarryOnlyTheTimestampWhenEnabled(): void
    {
        if (!interface_exists(StampHeaderMapperInterface::class)) {
            self::markTestSkipped('Introduced in Symfony 8.2.');
        }
        $mapper = new TraceContextHeaderMapper(workerMetrics: true, tracing: false);
        $headers = $mapper->toHeaders(new Envelope(new \stdClass(), [new TraceContextStamp(['traceparent' => 'ignored'], 42.5)]));
        self::assertSame(['traceway-sent-at' => '42.5'], $headers);
        self::assertSame(42.5, $mapper->toStamps($headers)[0]->getSentAt());
        self::assertSame([], $mapper->toStamps($headers + ['traceparent' => 'ignored'])[0]->getHeaders());
        self::assertSame([], $mapper->toStamps(['traceway-sent-at' => '1e800']));
        self::assertSame([], (new TraceContextHeaderMapper())->toStamps($headers));
    }
}
