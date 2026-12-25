<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\EventSubscriber;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Traceway\OpenTelemetryBundle\EventSubscriber\OtelLoggerFlushSubscriber;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class OtelLoggerFlushSubscriberTest extends TestCase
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

    public function testSubscribesToKernelAndConsoleTerminate(): void
    {
        $events = OtelLoggerFlushSubscriber::getSubscribedEvents();

        self::assertArrayHasKey(KernelEvents::TERMINATE, $events);
        self::assertArrayHasKey(ConsoleEvents::TERMINATE, $events);

        self::assertSame('flush', $events[KernelEvents::TERMINATE][0]);
        self::assertSame('flush', $events[ConsoleEvents::TERMINATE][0]);
        self::assertSame('onWorkerRunning', $events[WorkerRunningEvent::class][0]);
    }

    public function testFlushDoesNotThrowOnKernelTerminate(): void
    {
        $subscriber = new OtelLoggerFlushSubscriber();

        $subscriber->flush();

        $this->expectNotToPerformAssertions();
    }
}
