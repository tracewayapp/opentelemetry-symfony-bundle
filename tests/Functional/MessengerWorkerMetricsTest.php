<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Functional;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextStamp;
use Traceway\OpenTelemetryBundle\Messenger\WorkerMetrics;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class MessengerWorkerMetricsTest extends TestCase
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

    public function testMetricsOnlyWorkerCountsASuccessfulFailureTransportSend(): void
    {
        $kernel = new OpenTelemetryTestKernel([
            'traces' => ['enabled' => false],
            'metrics' => ['enabled' => true, 'messenger' => ['worker' => true]],
        ], frameworkConfig: [
            'messenger' => [
                'failure_transport' => 'failed',
                'transports' => [
                    'async' => ['dsn' => 'in-memory://', 'retry_strategy' => ['max_retries' => 0]],
                    'failed' => 'in-memory://',
                ],
                'routing' => [\stdClass::class => 'async'],
            ],
        ]);

        $kernel->boot();
        try {
            $container = $kernel->getContainer();
            $sent = $container->get('messenger.default_bus')->dispatch(new \stdClass());
            self::assertSame([], $sent->last(TraceContextStamp::class)->getHeaders());

            $failed = new WorkerMessageFailedEvent($sent->with(new ReceivedStamp('async')), 'async', new \DomainException('invalid order'));
            $container->get('event_dispatcher')->dispatch($failed);
            $points = $this->collectMetrics();
            self::assertSame(1, [...$points['traceway.messaging.messages.failed']->data->dataPoints][0]->value);
            self::assertSame(1, [...$points['traceway.messaging.messages.dead_lettered']->data->dataPoints][0]->value);
            self::assertArrayNotHasKey('traceway.messaging.messages.retried', $points);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testWorkerMetricsStayOffWhenOnlyBasicMessengerMetricsAreEnabled(): void
    {
        $kernel = new OpenTelemetryTestKernel([
            'metrics' => ['enabled' => true, 'messenger' => true],
        ]);
        $kernel->boot();
        try {
            self::assertFalse($kernel->getContainer()->has(WorkerMetrics::class));
        } finally {
            $kernel->shutdown();
        }
    }
}
