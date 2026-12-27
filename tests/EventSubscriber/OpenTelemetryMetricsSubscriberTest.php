<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\EventSubscriber;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\UpDownCounterInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetryMetricsSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OtelMetricsFlushSubscriber;
use Traceway\OpenTelemetryBundle\Metrics\DurationBoundaries;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class OpenTelemetryMetricsSubscriberTest extends TestCase
{
    use OTelTestTrait;

    private OpenTelemetryMetricsSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->setUpOTel();
        $this->subscriber = new OpenTelemetryMetricsSubscriber('test');
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testSubscribedEvents(): void
    {
        $events = OpenTelemetryMetricsSubscriber::getSubscribedEvents();

        self::assertArrayHasKey(KernelEvents::REQUEST, $events);
        self::assertArrayHasKey(KernelEvents::EXCEPTION, $events);
        self::assertArrayHasKey(KernelEvents::RESPONSE, $events);
        self::assertArrayHasKey(KernelEvents::FINISH_REQUEST, $events);
        self::assertArrayHasKey(KernelEvents::TERMINATE, $events);
    }

    public function testTerminateFinishesARequestWhoseResponseAndFinishEventsWereSkipped(): void
    {
        $request = Request::create('/en/admin/post/', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response('', 302)));

        $metrics = $this->collectMetrics();
        $durationPoints = [...$metrics['http.server.request.duration']->data->dataPoints];
        self::assertCount(1, $durationPoints);
        self::assertSame(1, $durationPoints[0]->count);
        self::assertSame(302, $durationPoints[0]->attributes->get('http.response.status_code'));

        $active = [...$metrics['http.server.active_requests']->data->dataPoints];
        self::assertSame(0, array_sum(array_map(static fn ($p): int|float => $p->value, $active)), 'active requests must come back down');
    }

    public function testTerminateAfterTheNormalPathRecordsNothingTwice(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 200)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response('', 200)));

        $metrics = $this->collectMetrics();
        self::assertSame(1, [...$metrics['http.server.request.duration']->data->dataPoints][0]->count);
        $active = [...$metrics['http.server.active_requests']->data->dataPoints];
        self::assertSame(0, array_sum(array_map(static fn ($p): int|float => $p->value, $active)));
    }

    public function testTerminateFallbackRunsBeforeTheMetricsFlush(): void
    {
        $terminate = OpenTelemetryMetricsSubscriber::getSubscribedEvents()[KernelEvents::TERMINATE];
        $flush = OtelMetricsFlushSubscriber::getSubscribedEvents()[KernelEvents::TERMINATE];
        \assert(\is_array($terminate) && \is_array($flush));

        self::assertGreaterThan($flush[1], $terminate[1]);
    }

    public function testResetBringsActiveRequestsBackDownForARequestFreedBeforeItFinished(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/aborted');
        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        // The worker drops the request without kernel.terminate, which empties the WeakMap entry.
        unset($request);

        $this->subscriber->reset();

        $active = [...$this->collectMetrics()['http.server.active_requests']->data->dataPoints];
        self::assertSame(0, array_sum(array_map(static fn ($p): int|float => $p->value, $active)));
    }

    public function testDurationCoversSendingTheResponse(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/export');
        $request->server->set('REQUEST_TIME_FLOAT', microtime(true) - 2.0);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new StreamedResponse(static fn () => null)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        self::assertSame(1, [...$this->collectMetrics()['http.server.active_requests']->data->dataPoints][0]->value, 'still streaming');

        usleep(20_000);
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $point = [...$this->collectMetrics()['http.server.request.duration']->data->dataPoints][0];
        self::assertGreaterThanOrEqual(2.02, $point->sum, 'from REQUEST_TIME_FLOAT, like the request span, to the end of the stream');
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testFailedStreamBeforeHeadersIsMeasuredEvenWithoutTerminate(): void
    {
        self::assertFalse(headers_sent());
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/export');
        $response = new StreamedResponse(static fn () => throw new \RuntimeException('stream failed'));
        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));

        try {
            $response->sendContent();
            self::fail('Expected the original exception.');
        } catch (\RuntimeException $e) {
            self::assertSame('stream failed', $e->getMessage());
        }

        $this->subscriber->reset();
        $attributes = [...$this->collectMetrics()['http.server.request.duration']->data->dataPoints][0]->attributes;
        self::assertSame(500, $attributes->get('http.response.status_code'));
        self::assertSame(\RuntimeException::class, $attributes->get('error.type'));
    }

    public function testResponseWithoutTerminateIsMeasuredOnReset(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/esi-fragment');
        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        unset($request);
        usleep(50_000);

        $this->subscriber->reset();

        $point = [...$this->collectMetrics()['http.server.request.duration']->data->dataPoints][0];
        self::assertSame(1, $point->count);
        self::assertLessThan(0.05, $point->sum, 'up to its response, not up to the reset');
    }

    public function testMainRequestEmitsDurationAndActiveCount(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 200)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();

        self::assertArrayHasKey('http.server.request.duration', $metrics);
        $duration = $metrics['http.server.request.duration'];
        self::assertSame('s', $duration->unit);

        $durationPoints = [...$duration->data->dataPoints];
        self::assertCount(1, $durationPoints);
        self::assertSame(1, $durationPoints[0]->count);

        $attr = $durationPoints[0]->attributes->toArray();
        self::assertSame('GET', $attr['http.request.method']);
        self::assertSame('http', $attr['url.scheme']);
        self::assertSame(200, $attr['http.response.status_code']);
        self::assertArrayNotHasKey('error.type', $attr);

        self::assertArrayHasKey('http.server.active_requests', $metrics);
        $active = [...$metrics['http.server.active_requests']->data->dataPoints];
        self::assertSame(0, array_sum(array_map(static fn ($p): int|float => $p->value, $active)));
    }

    public function testRouteAttributeUsesTemplate(): void
    {
        $request = Request::create('/api/items/42', 'GET');
        $request->attributes->set('_route', 'api_item_show');
        $request->attributes->set('_route_params', ['id' => '42']);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onRoute(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 200)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        $points = [...$metrics['http.server.request.duration']->data->dataPoints];
        self::assertSame('/api/items/{id}', $points[0]->attributes->toArray()['http.route']);
    }

    public function testExceptionAddsErrorType(): void
    {
        $request = Request::create('/api/error', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \RuntimeException('boom');

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 500)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        $points = [...$metrics['http.server.request.duration']->data->dataPoints];
        self::assertSame('RuntimeException', $points[0]->attributes->toArray()['error.type']);
    }

    public function testHandledClientErrorExceptionEmitsNoErrorType(): void
    {
        $request = Request::create('/api/error', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('bad');

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 400)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        $attr = [...$metrics['http.server.request.duration']->data->dataPoints][0]->attributes->toArray();
        self::assertArrayNotHasKey('error.type', $attr, 'a framework-handled 4xx is not an error per semconv');
        self::assertSame(400, $attr['http.response.status_code']);
    }

    public function testDurationCarriesProtocolVersionButActiveRequestsDoesNot(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('ok')));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        $duration = [...$metrics['http.server.request.duration']->data->dataPoints][0]->attributes->toArray();
        self::assertSame('1.1', $duration['network.protocol.version']);

        $active = [...$metrics['http.server.active_requests']->data->dataPoints][0]->attributes->toArray();
        self::assertArrayNotHasKey('network.protocol.version', $active, 'not part of the active_requests spec table');
    }

    public function testUnhandledExceptionStillRecordsDuration(): void
    {
        $request = Request::create('/api/error', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('boom')));
        // No response event: exception propagates; FINISH_REQUEST still fires.
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $metrics = $this->collectMetrics();
        $points = [...$metrics['http.server.request.duration']->data->dataPoints];
        self::assertCount(1, $points, 'failed requests must still be measured');
        $attr = $points[0]->attributes->toArray();
        self::assertSame('RuntimeException', $attr['error.type']);
        self::assertArrayNotHasKey('http.response.status_code', $attr, 'no status was sent');
    }

    public function testExceptionWithErrorResponseUsesFqcnErrorType(): void
    {
        $request = Request::create('/api/error', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException(null, 'down');

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 503)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        $points = [...$metrics['http.server.request.duration']->data->dataPoints];
        self::assertSame(
            \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException::class,
            $points[0]->attributes->toArray()['error.type'],
        );
    }

    public function testAnonymousExceptionFallsBackToParentClass(): void
    {
        $request = Request::create('/api/error', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new class('boom') extends \RuntimeException {};

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 500)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        $points = [...$metrics['http.server.request.duration']->data->dataPoints];
        self::assertSame('RuntimeException', $points[0]->attributes->toArray()['error.type']);
    }

    public function testDurationHistogramUsesSecondBasedBuckets(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 200)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        $points = [...$metrics['http.server.request.duration']->data->dataPoints];
        self::assertSame(
            DurationBoundaries::SECONDS,
            $points[0]->explicitBounds,
        );
    }

    public function testExcludedPathEmitsNothing(): void
    {
        $subscriber = new OpenTelemetryMetricsSubscriber('test', ['/health']);
        $request = Request::create('/health', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        self::assertSame([], $this->collectMetrics());
    }

    public function testSubRequestEmitsNothing(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));
        $this->subscriber->onRoute(new RequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, new \RuntimeException('boom')));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, new Response()));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST));

        self::assertSame([], $this->collectMetrics());
    }

    public function testEventsForUntrackedRequestAreNoOps(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        // No onRequest call beforehand: the subscriber has no state for this request
        // (e.g. excluded path scenario, or middleware ordering edge case).
        $this->subscriber->onRoute(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('boom')));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        self::assertSame([], $this->collectMetrics());
    }

    public function testBodySizesFromContentLengthHeaders(): void
    {
        $request = Request::create('/upload', 'POST');
        $request->headers->set('Content-Length', '1024');
        $response = new Response('hello', 200);
        $response->headers->set('Content-Length', '5');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();

        self::assertArrayHasKey('http.server.request.body.size', $metrics);
        $reqPts = [...$metrics['http.server.request.body.size']->data->dataPoints];
        self::assertSame(1024, $reqPts[0]->sum);

        self::assertArrayHasKey('http.server.response.body.size', $metrics);
        $resPts = [...$metrics['http.server.response.body.size']->data->dataPoints];
        self::assertSame(5, $resPts[0]->sum);
    }

    public function testNoBodySizeEmittedWithoutContentLength(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 200)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        self::assertArrayNotHasKey('http.server.request.body.size', $metrics);
        self::assertArrayNotHasKey('http.server.response.body.size', $metrics);
    }

    public function testActiveRequestsIncrementsAndDecrements(): void
    {
        $request1 = Request::create('/a', 'GET');
        $request2 = Request::create('/b', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request1, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onRequest(new RequestEvent($kernel, $request2, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request1, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request1, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request1, new Response()));

        // Snapshot while request2 is still in flight
        $mid = $this->collectMetrics();
        $active = $mid['http.server.active_requests'] ?? null;
        self::assertNotNull($active);

        $sum = 0;
        foreach ($active->data->dataPoints as $point) {
            $sum += $point->value;
        }
        self::assertSame(1, $sum, 'One request still active');

        $this->subscriber->onResponse(new ResponseEvent($kernel, $request2, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request2, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request2, new Response()));
    }

    public function testResetClearsCachedMeter(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $this->subscriber->reset();

        $request2 = Request::create('/api/items', 'GET');
        $this->subscriber->onRequest(new RequestEvent($kernel, $request2, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request2, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request2, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request2, new Response()));

        $metrics = $this->collectMetrics();
        self::assertArrayHasKey('http.server.request.duration', $metrics);
        $points = [...$metrics['http.server.request.duration']->data->dataPoints];
        self::assertSame(2, $points[0]->count);
    }

    public function testOnRequestSwallowsActiveCounterFailure(): void
    {
        $this->injectBrokenActiveRequestsCounter();

        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 200)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $metrics = $this->collectMetrics();
        self::assertArrayHasKey('http.server.request.duration', $metrics);
    }

    public function testOnResponseSwallowsDurationRecordingFailure(): void
    {
        $this->injectBrokenDurationHistogram();

        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 200)));
        $this->subscriber->onFinishRequest(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        self::assertTrue(true);
    }

    private function injectBrokenActiveRequestsCounter(): void
    {
        $broken = $this->createStub(UpDownCounterInterface::class);
        $broken->method('add')->willThrowException(new \RuntimeException('metrics down'));

        $reflection = new \ReflectionClass($this->subscriber);
        $property = $reflection->getProperty('activeRequests');
        $property->setValue($this->subscriber, $broken);
    }

    private function injectBrokenDurationHistogram(): void
    {
        $broken = $this->createStub(HistogramInterface::class);
        $broken->method('record')->willThrowException(new \RuntimeException('metrics down'));

        $reflection = new \ReflectionClass($this->subscriber);
        $property = $reflection->getProperty('duration');
        $property->setValue($this->subscriber, $broken);
    }

    public function testAnExceptionInATerminateListenerComesTooLateForTheMeasurement(): void
    {
        $subscriber = new OpenTelemetryMetricsSubscriber('test-meter');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('SMTP down')));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response(status: 500)));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response(status: 500)));

        $points = [...$this->collectMetrics()['http.server.request.duration']->data->dataPoints];
        self::assertCount(1, $points);
        self::assertSame(200, $points[0]->attributes->get('http.response.status_code'));
    }

    public function testARequestFreedWithoutTerminateIsMeasuredRightAway(): void
    {
        $subscriber = new OpenTelemetryMetricsSubscriber('test-meter');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        unset($request);

        $metrics = $this->collectMetrics();
        self::assertSame(1, [...$metrics['http.server.request.duration']->data->dataPoints][0]->count);
        self::assertSame(0, [...$metrics['http.server.active_requests']->data->dataPoints][0]->value);
    }
}
