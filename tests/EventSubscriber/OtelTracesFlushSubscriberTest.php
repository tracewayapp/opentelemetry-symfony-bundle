<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\EventSubscriber;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Worker;
use Traceway\OpenTelemetryBundle\EventSubscriber\ConsoleSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OtelTracesFlushSubscriber;

final class OtelTracesFlushSubscriberTest extends TestCase
{
    private InMemoryExporter $exporter;

    protected function setUp(): void
    {
        Globals::reset();
        $this->exporter = new InMemoryExporter();
        $provider = new TracerProvider(new BatchSpanProcessor($this->exporter, Clock::getDefault()));
        Globals::registerInitializer(static fn (Configurator $configurator) => $configurator->withTracerProvider($provider));
    }

    protected function tearDown(): void
    {
        Globals::reset();
    }

    public function testRunsAfterTheSpansItExportsHaveEnded(): void
    {
        $flush = OtelTracesFlushSubscriber::getSubscribedEvents();

        self::assertLessThan(OpenTelemetrySubscriber::getSubscribedEvents()[KernelEvents::TERMINATE][1][1], $flush[KernelEvents::TERMINATE][1]);
        self::assertLessThan(ConsoleSubscriber::getSubscribedEvents()[ConsoleEvents::TERMINATE][1], $flush[ConsoleEvents::TERMINATE][1]);
    }

    public function testFlushExportsWhatTheBatchProcessorHolds(): void
    {
        $this->span();
        self::assertSame([], $this->exporter->getSpans());

        (new OtelTracesFlushSubscriber())->flush();

        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testAWorkerExportsOnceItRunsOutOfMessages(): void
    {
        $subscriber = new OtelTracesFlushSubscriber();
        $worker = $this->createStub(Worker::class);

        $this->span();
        $subscriber->onWorkerRunning(new WorkerRunningEvent($worker, false));
        self::assertSame([], $this->exporter->getSpans(), 'busy workers are left to the batch processor');

        $subscriber->onWorkerRunning(new WorkerRunningEvent($worker, true));
        self::assertCount(1, $this->exporter->getSpans());

        $this->span();
        $subscriber->onWorkerRunning(new WorkerRunningEvent($worker, true));
        self::assertCount(1, $this->exporter->getSpans(), 'not on every idle poll');
    }

    private function span(): void
    {
        Globals::tracerProvider()->getTracer('test')->spanBuilder('job')->startSpan()->end();
    }
}
