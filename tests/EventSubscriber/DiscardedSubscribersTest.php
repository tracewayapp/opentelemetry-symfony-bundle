<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\EventSubscriber;

use OpenTelemetry\SDK\Metrics\Data\Histogram;
use OpenTelemetry\SDK\Metrics\Data\Sum;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetryMetricsSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

/** A runtime that builds a kernel per request and drops it without kernel.terminate. */
final class DiscardedSubscribersTest extends TestCase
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

    public function testRequestIsRecordedWhenTheKernelIsDroppedWithoutTerminate(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new OpenTelemetrySubscriber());
        $dispatcher->addSubscriber(new OpenTelemetryMetricsSubscriber());
        $request = Request::create('/');
        $request->attributes->set('_controller', static fn (): Response => new Response('ok'));
        (new HttpKernel($dispatcher, new ControllerResolver()))->handle($request);

        unset($dispatcher);
        gc_collect_cycles();

        self::assertCount(1, $this->exporter->getSpans());
        $metrics = $this->collectMetrics();
        self::assertInstanceOf(Histogram::class, $metrics['http.server.request.duration']->data);
        self::assertSame(1, [...$metrics['http.server.request.duration']->data->dataPoints][0]->count);
        self::assertInstanceOf(Sum::class, $metrics['http.server.active_requests']->data);
        self::assertSame(0, [...$metrics['http.server.active_requests']->data->dataPoints][0]->value);
    }
}
