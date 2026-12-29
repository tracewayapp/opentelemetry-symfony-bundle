<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\EventSubscriber;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;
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
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\PolicySampler;
use Traceway\OpenTelemetryBundle\Instrumentation\SamplingVoterInterface;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class OpenTelemetrySubscriberTest extends TestCase
{
    use OTelTestTrait;

    private OpenTelemetrySubscriber $subscriber;

    protected function setUp(): void
    {
        $this->setUpOTel();
        $this->subscriber = new OpenTelemetrySubscriber();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testSubscribedEvents(): void
    {
        $events = OpenTelemetrySubscriber::getSubscribedEvents();

        self::assertArrayHasKey(KernelEvents::REQUEST, $events);
        self::assertArrayHasKey(KernelEvents::EXCEPTION, $events);
        self::assertArrayHasKey(KernelEvents::RESPONSE, $events);
        self::assertArrayHasKey(KernelEvents::FINISH_REQUEST, $events);
        self::assertArrayHasKey(KernelEvents::TERMINATE, $events);
    }

    public function testMainRequestCreatesServerSpan(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 200)));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame(SpanKind::KIND_SERVER, $spans[0]->getKind());
    }

    public function testTerminateDetachesTheScopeWhenFinishRequestNeverFired(): void
    {
        $request = Request::create('/en/admin/post/', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertNotNull(Context::storage()->scope());

        // Symfony 8.1.0 skipped kernel.response and kernel.finish_request when an exception listener set a response.
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response('', 302)));

        self::assertNull(Context::storage()->scope(), 'the request scope must not outlive the request');
        self::assertCount(1, $this->exporter->getSpans());
        self::assertSame(302, $this->exporter->getSpans()[0]->getAttributes()->get('http.response.status_code'), 'status taken from the response that was sent');
    }

    public function testTerminateFirstDetachesASubRequestScopeLeftAboveTheMainOne(): void
    {
        $main = Request::create('/page');
        $fragment = Request::create('/_fragment');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $main, HttpKernelInterface::MAIN_REQUEST));
        $mainScope = Context::storage()->scope();
        // The sub-request skips kernel.finish_request, so its scope stays on top.
        $this->subscriber->onRequest(new RequestEvent($kernel, $fragment, HttpKernelInterface::SUB_REQUEST));
        self::assertNotSame($mainScope, Context::storage()->scope());

        $this->subscriber->onTerminate(new TerminateEvent($kernel, $main, new Response()));

        self::assertNull(Context::storage()->scope(), 'both scopes are detached');
        self::assertCount(2, $this->exporter->getSpans(), 'the sub-request span is ended, not lost');
    }

    public function testResetEndsAndDetachesAnAbortedRequest(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $this->subscriber->onRequest(new RequestEvent($kernel, Request::create('/aborted'), HttpKernelInterface::MAIN_REQUEST));
        self::assertNotNull(Context::storage()->scope());

        // A worker resets services after a request that never reached kernel.terminate.
        $this->subscriber->reset();

        self::assertNull(Context::storage()->scope(), 'an aborted request must not leave its scope for the next one');
        self::assertCount(1, $this->exporter->getSpans(), 'the aborted request span is ended, not lost');

        $next = Request::create('/next');
        $this->subscriber->onRequest(new RequestEvent($kernel, $next, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $next, new Response()));
        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertFalse($spans[1]->getParentContext()->isValid(), 'the next request starts a new trace');
    }

    public function testScopeIsDetachedExactlyOnceOnTheNormalPath(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $outerContext = Context::getCurrent()->with(Context::createKey('outer'), true);
        $outer = $outerContext->activate();

        try {
            $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

            self::assertSame($outerContext, Context::getCurrent(), 'terminate must not detach a scope that is not the request\'s');
        } finally {
            $outer->detach();
        }
    }

    public function testSpanNameUpdatedAfterRouting(): void
    {
        $request = Request::create('/api/items/42', 'GET');
        $request->attributes->set('_route', 'api_item_show');
        $request->attributes->set('_route_params', ['id' => '42']);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onRoute(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame('GET /api/items/{id}', $spans[0]->getName());
    }

    public function testExceptionRecordedOnSpan(): void
    {
        $request = Request::create('/api/error', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \RuntimeException('Something broke');

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 500)));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertSame('Something broke', $spans[0]->getStatus()->getDescription());

        $events = $spans[0]->getEvents();
        self::assertNotEmpty($events);
        self::assertSame('exception', $events[0]->getName());
    }

    public function testResponseStatusCodeRecorded(): void
    {
        $request = Request::create('/api/items', 'POST');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 201)));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();
        self::assertSame(201, $attributes['http.response.status_code']);
    }

    public function testErrorStatusThreshold(): void
    {
        $subscriber = new OpenTelemetrySubscriber(errorStatusThreshold: 400);
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 404)));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
    }

    public function testExcludedPathSkipsSpan(): void
    {
        $subscriber = new OpenTelemetrySubscriber(excludedPaths: ['/health']);
        $request = Request::create('/health', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        self::assertNull($request->attributes->get('_otel.span'));
        self::assertEmpty($this->exporter->getSpans());
    }

    public function testRecordClientIpDisabled(): void
    {
        $subscriber = new OpenTelemetrySubscriber(recordClientIp: false);
        $request = Request::create('/api/items', 'GET', server: ['REMOTE_ADDR' => '192.168.1.1']);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();
        self::assertArrayNotHasKey('client.address', $attributes);
    }

    public function testOverlappingRouteParamsReplacedPerSegment(): void
    {
        $request = Request::create('/api/users/123/posts/12', 'GET');
        $request->attributes->set('_route', 'api_user_post_show');
        $request->attributes->set('_route_params', [
            'userId' => '123',
            'postId' => '12',
        ]);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onRoute(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame('GET /api/users/{userId}/posts/{postId}', $spans[0]->getName());
    }

    public function testBodySizeFromContentLengthHeader(): void
    {
        $request = Request::create('/api/items', 'POST', server: [
            'HTTP_CONTENT_LENGTH' => '256',
        ]);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $response = new Response('Hello World', 200, ['Content-Length' => '11']);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, $response));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();
        self::assertSame(256, $attributes['http.request.body.size']);
        self::assertSame(11, $attributes['http.response.body.size']);
    }

    public function testBodySizeFallbackFromContent(): void
    {
        $request = Request::create('/api/items', 'POST', content: '{"name":"Test"}');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $response = new Response('{"id":1}');

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, $response));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();
        self::assertArrayNotHasKey('http.request.body.size', $attributes, 'Request body size only set from Content-Length header');
        self::assertArrayNotHasKey('http.response.body.size', $attributes, 'Response body size only set from Content-Length header');
    }

    public function testRequestAttributesIncluded(): void
    {
        $request = Request::create('https://example.com/api/items', 'POST');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();

        self::assertSame('POST', $attributes['http.request.method']);
        self::assertSame('/api/items', $attributes['url.path']);
        self::assertSame('https', $attributes['url.scheme']);
        self::assertSame('example.com', $attributes['server.address']);
    }

    public function testQueryStringCaptured(): void
    {
        $request = Request::create('/api/items?page=2&limit=10', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();

        self::assertStringContainsString('page=2', $attributes['url.query']);
        self::assertStringContainsString('limit=10', $attributes['url.query']);
    }

    public function testQueryStringNullWhenAbsent(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();

        self::assertArrayNotHasKey('url.query', $attributes);
    }

    public function testSubRequestCreatesInternalSpan(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $mainRequest = Request::create('/main', 'GET');
        $subRequest = Request::create('/sub', 'GET');

        $this->subscriber->onRequest(new RequestEvent($kernel, $mainRequest, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onRequest(new RequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));

        $this->subscriber->onResponse(new ResponseEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST, new Response()));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));
        $this->subscriber->onFinishRequestEndSpan(new FinishRequestEvent($kernel, $subRequest, HttpKernelInterface::SUB_REQUEST));

        $this->subscriber->onResponse(new ResponseEvent($kernel, $mainRequest, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $mainRequest, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $mainRequest, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);

        $subSpan = $spans[0];
        $mainSpan = $spans[1];

        self::assertSame(SpanKind::KIND_INTERNAL, $subSpan->getKind());
        self::assertSame(SpanKind::KIND_SERVER, $mainSpan->getKind());

        self::assertSame(
            $mainSpan->getContext()->getTraceId(),
            $subSpan->getContext()->getTraceId(),
        );
        self::assertSame(
            $mainSpan->getContext()->getSpanId(),
            $subSpan->getParentSpanId(),
        );
    }

    public function testServiceVersionAttributeIsNotPresent(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();

        self::assertArrayNotHasKey('service.version', $attributes);
    }

    public function testIncomingTraceContextCreatesChildSpan(): void
    {
        $traceId = str_repeat('a', 32);
        $parentSpanId = str_repeat('b', 16);

        $request = Request::create('/api/items', 'GET');
        $request->headers->set('traceparent', "00-{$traceId}-{$parentSpanId}-01");
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame($traceId, $spans[0]->getContext()->getTraceId());
        self::assertSame($parentSpanId, $spans[0]->getParentSpanId());
    }

    public function testRequestTimeFloatUsedAsStartTimestamp(): void
    {
        $requestTime = 1700000000.123;
        $request = Request::create('/api/items', 'GET', server: [
            'REQUEST_TIME_FLOAT' => $requestTime,
        ]);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);

        $expectedNanos = (int) ($requestTime * 1_000_000_000);
        self::assertSame($expectedNanos, $spans[0]->getStartEpochNanos());
    }

    public function testMainRequestSpanNotEndedOnFinishRequest(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/api/items', 'GET');

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestEndSpan(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        self::assertEmpty($this->exporter->getSpans());

        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testErrorStatusNotOverwrittenByThresholdWhenExceptionWasRecorded(): void
    {
        $subscriber = new OpenTelemetrySubscriber(errorStatusThreshold: 500);
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \RuntimeException('Oops');

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 500)));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertSame('Oops', $spans[0]->getStatus()->getDescription());
    }

    public function testHandledClientErrorExceptionLeavesStatusUnset(): void
    {
        $subscriber = new OpenTelemetrySubscriber(errorStatusThreshold: 500);
        $request = Request::create('/missing', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('nope');

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 404)));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame(StatusCode::STATUS_UNSET, $spans[0]->getStatus()->getCode(), 'semconv: 4xx MUST leave SERVER span status unset');
        self::assertFalse($spans[0]->getAttributes()->has('error.type'));
        self::assertNotEmpty($spans[0]->getEvents(), 'the exception event itself is still recorded');
    }

    public function testServerErrorHttpExceptionStillMarksError(): void
    {
        $subscriber = new OpenTelemetrySubscriber(errorStatusThreshold: 500);
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException(null, 'down');

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 503)));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertSame(
            \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException::class,
            $spans[0]->getAttributes()->get('error.type'),
        );
    }

    public function testRecordExceptionMinStatusSkipsClientErrorExceptionEvent(): void
    {
        $subscriber = new OpenTelemetrySubscriber(recordExceptionMinStatus: 500);
        $request = Request::create('/.env', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('nope');

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 404)));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame([], $spans[0]->getEvents(), 'exception event below the threshold is not recorded');
        self::assertSame(StatusCode::STATUS_UNSET, $spans[0]->getStatus()->getCode());
        self::assertSame(404, $spans[0]->getAttributes()->get('http.response.status_code'));
    }

    public function testRecordExceptionMinStatusStillRecordsServerErrorHttpException(): void
    {
        $subscriber = new OpenTelemetrySubscriber(recordExceptionMinStatus: 500);
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException(null, 'down');

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 503)));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertNotEmpty($spans[0]->getEvents());
        self::assertSame('exception', $spans[0]->getEvents()[0]->getName());
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
    }

    public function testRecordExceptionMinStatusStillRecordsNonHttpException(): void
    {
        $subscriber = new OpenTelemetrySubscriber(recordExceptionMinStatus: 500);
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('boom')));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 500)));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertNotEmpty($spans[0]->getEvents());
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
    }

    public function testDefaultRecordsClientErrorExceptionEvent(): void
    {
        $request = Request::create('/missing', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);
        $exception = new \Symfony\Component\HttpKernel\Exception\NotFoundHttpException('nope');

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $exception));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 404)));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertNotEmpty($spans[0]->getEvents(), 'default keeps recording every exception');
    }

    public function testNetworkPeerAddressRecorded(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame('127.0.0.1', $attributes['network.peer.address']);
    }

    public function testListenerConvertedExceptionTo4xxLeavesStatusUnset(): void
    {
        $subscriber = new OpenTelemetrySubscriber(errorStatusThreshold: 500);
        $request = Request::create('/missing', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        // A plain exception that a listener (e.g. #[WithHttpStatus(404)]) later maps to a 404 response.
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \DomainException('not found')));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 404)));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame(StatusCode::STATUS_UNSET, $spans[0]->getStatus()->getCode());
        self::assertFalse($spans[0]->getAttributes()->has('error.type'));
    }

    public function testUnhandledExceptionMarksErrorWithErrorType(): void
    {
        $subscriber = new OpenTelemetrySubscriber(errorStatusThreshold: 500);
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('boom')));
        // No response event: kernel is rethrowing ($catch = false); FINISH_REQUEST still fires.
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onFinishRequestEndSpan(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $spans = $this->exporter->getSpans();
        self::assertSame(StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
        self::assertSame('RuntimeException', $spans[0]->getAttributes()->get('error.type'));
    }

    public function testOnRouteWithNonArrayRouteParams(): void
    {
        $request = Request::create('/api/items', 'GET');
        $request->attributes->set('_route', 'api_item_list');
        $request->attributes->set('_route_params', null);
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onRoute(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame('GET', $spans[0]->getName(), 'no template can be synthesized, so the span keeps the bare method name');
        self::assertFalse($spans[0]->getAttributes()->has('http.route'), 'a raw concrete path must not be emitted as http.route');
    }

    public function testOnRouteWithoutSpanIsNoop(): void
    {
        $subscriber = new OpenTelemetrySubscriber(excludedPaths: ['/api']);
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onRoute(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testOnExceptionWithoutSpanIsNoop(): void
    {
        $subscriber = new OpenTelemetrySubscriber(excludedPaths: ['/api']);
        $request = Request::create('/api/error', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('err')));

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testOnResponseWithoutSpanIsNoop(): void
    {
        $subscriber = new OpenTelemetrySubscriber(excludedPaths: ['/api']);
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testTracewayDistributedTraceIdHeaderRecorded(): void
    {
        $request = Request::create('/api/items', 'GET');
        $request->headers->set('traceway-trace-id', 'abc-123-distributed');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();

        self::assertSame('abc-123-distributed', $attributes['traceway.distributed_trace_id']);
    }

    public function testTracewayDistributedTraceIdAbsentWhenHeaderMissing(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();

        self::assertArrayNotHasKey('traceway.distributed_trace_id', $attributes);
    }

    public function testInitialSpanNameIsBareMethod(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame('GET', $spans[0]->getName());
        self::assertArrayNotHasKey('http.route', $spans[0]->getAttributes()->toArray());
    }

    public function testUnknownMethodNormalizedToOther(): void
    {
        $request = Request::create('/api/items', 'FOO');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        $attributes = $spans[0]->getAttributes()->toArray();

        self::assertSame('HTTP', $spans[0]->getName());
        self::assertSame('_OTHER', $attributes['http.request.method']);
        self::assertSame('FOO', $attributes['http.request.method_original']);
    }

    public function testExceptionSetsErrorType(): void
    {
        $request = Request::create('/api/error', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('boom')));
        // Unhandled: HttpKernel fires FINISH_REQUEST before rethrowing; no response/terminate happens.
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestEndSpan(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        $spans = $this->exporter->getSpans();
        self::assertSame(\RuntimeException::class, $spans[0]->getAttributes()->toArray()['error.type']);
    }

    public function testServerErrorStatusSetsErrorType(): void
    {
        $request = Request::create('/api/items', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response('', 503)));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $spans = $this->exporter->getSpans();
        self::assertSame('503', $spans[0]->getAttributes()->toArray()['error.type']);
    }

    public function testSensitiveQueryParamsRedacted(): void
    {
        $request = Request::create('/download?sig=secret123&page=2', 'GET');
        $kernel = $this->createStub(HttpKernelInterface::class);

        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();

        // url.full is client-only per semconv and no longer emitted on server spans.
        self::assertArrayNotHasKey('url.full', $attributes);
        self::assertStringNotContainsString('secret123', $attributes['url.query']);
        self::assertStringContainsString('page=2', $attributes['url.query']);
    }

    public function testSubRequestWithoutATracedMainRequestStartsNoTrace(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $this->subscriber->onRequest(new RequestEvent($kernel, Request::create('/_fragment'), HttpKernelInterface::SUB_REQUEST));

        self::assertNull(Context::storage()->scope());
    }

    public function testSubRequestThatThrewIsMarkedAsFailed(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $main = Request::create('/');
        $fragment = Request::create('/_fragment');
        $this->subscriber->onRequest(new RequestEvent($kernel, $main, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onRequest(new RequestEvent($kernel, $fragment, HttpKernelInterface::SUB_REQUEST));
        $finish = new FinishRequestEvent($kernel, $fragment, HttpKernelInterface::SUB_REQUEST);
        $this->subscriber->onFinishRequestDetachScope($finish);
        $this->subscriber->onFinishRequestEndSpan($finish);

        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('_OTHER', $span->getAttributes()->get('error.type'));
        $this->subscriber->reset();
    }

    public function testRenderedErrorPageIsNotAnErrorOfItsOwn(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $this->subscriber->onRequest(new RequestEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST));
        $errorPage = Request::create('/');
        $errorPage->attributes->set('exception', new \RuntimeException('boom'));
        $this->subscriber->onRequest(new RequestEvent($kernel, $errorPage, HttpKernelInterface::SUB_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $errorPage, HttpKernelInterface::SUB_REQUEST, new Response('', 500)));
        $finish = new FinishRequestEvent($kernel, $errorPage, HttpKernelInterface::SUB_REQUEST);
        $this->subscriber->onFinishRequestDetachScope($finish);
        $this->subscriber->onFinishRequestEndSpan($finish);

        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        self::assertSame(500, $span->getAttributes()->get('http.response.status_code'));
        $this->subscriber->reset();
    }

    public function testPathAndRouteIncludeTheApplicationRoot(): void
    {
        $request = Request::create('/shop/index.php/items/5', 'GET', [], [], [], ['SCRIPT_FILENAME' => '/var/www/shop/index.php', 'SCRIPT_NAME' => '/shop/index.php']);
        $request->attributes->set('_route', 'item');
        $request->attributes->set('_route_params', ['id' => '5']);

        $attributes = $this->serve($request, new Response())->getAttributes();

        self::assertSame('/shop/index.php/items/5', $attributes->get('url.path'));
        self::assertSame('/shop/items/{id}', $attributes->get('http.route'));
    }

    public function testStreamedCallbackRunsInsideTheRequestSpan(): void
    {
        $response = new StreamedResponse(static function (): void {
            Globals::tracerProvider()->getTracer('app')->spanBuilder('chunk')->startSpan()->end();
            usleep(20_000);
        });

        $span = $this->serve(Request::create('/export'), $response);

        $chunk = $this->exporter->getSpans()[0];
        self::assertSame('chunk', $chunk->getName());
        self::assertSame($span->getSpanId(), $chunk->getParentSpanId());
        self::assertGreaterThanOrEqual(20_000_000, $span->getEndEpochNanos() - $chunk->getStartEpochNanos());
        self::assertNull(Context::storage()->scope());
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testFailingStreamMarksTheRequest(): void
    {
        self::assertFalse(headers_sent());
        $response = new StreamedResponse(static fn () => throw new \RuntimeException('db gone'));

        try {
            $this->serve(Request::create('/export'), $response);
            self::fail('the exception reaches the caller');
        } catch (\RuntimeException) {
        }
        self::assertNull(Context::storage()->scope());

        OpenSpan::closeAll();
        $span = $this->exporter->getSpans()[0];
        self::assertSame(500, $span->getAttributes()->get('http.response.status_code'));
        self::assertSame(200, $response->getStatusCode(), 'Instrumentation never changes the application response.');
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame(\RuntimeException::class, $span->getAttributes()->get('error.type'));
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testStreamFailureRespectsTheExceptionThresholdWhenTheKernelReportsItAgain(): void
    {
        self::assertFalse(headers_sent());
        $this->subscriber = new OpenTelemetrySubscriber(recordExceptionMinStatus: 500);
        $request = Request::create('/export');
        $failure = new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('private');
        try {
            $this->serve($request, new StreamedResponse(static fn () => throw $failure));
            self::fail('The application must receive its original exception.');
        } catch (\Throwable $error) {
            self::assertSame($failure, $error);
        }
        $this->subscriber->onException(new ExceptionEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $failure));
        $ref = \WeakReference::create($failure);
        unset($failure, $error);
        gc_collect_cycles();
        self::assertNull($ref->get());
        $this->subscriber->reset();
        $span = $this->exporter->getSpans()[0];
        self::assertSame(403, $span->getAttributes()->get('http.response.status_code'));
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        self::assertCount(0, $span->getEvents());
    }

    public function testRequestCutShortIsExportedAtShutdown(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $this->subscriber->onRequest(new RequestEvent($kernel, Request::create('/exit'), HttpKernelInterface::MAIN_REQUEST));

        OpenSpan::closeAll();

        self::assertCount(1, $this->exporter->getSpans(), 'exit() and a client that disconnects skip kernel.terminate');
        self::assertNull(Context::storage()->scope());
    }

    public function testWorkOfTerminateListenersIsNotPartOfTheRequest(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $terminate = new TerminateEvent($kernel, $request, new Response());
        $this->subscriber->onTerminateStart($terminate);
        usleep(50_000);
        $this->subscriber->onTerminate($terminate);

        $span = $this->exporter->getSpans()[0];
        self::assertLessThan(50_000_000, $span->getEndEpochNanos() - $span->getStartEpochNanos());
    }

    public function testConfiguredHeadersAreCapturedAndCredentialsRedacted(): void
    {
        $this->subscriber = new OpenTelemetrySubscriber(capturedRequestHeaders: ['X-Tenant', 'Authorization', 'X-Missing'], capturedResponseHeaders: [1 => 'X-Cache', 3 => 'Set-Cookie']);
        $request = Request::create('/');
        $request->headers->set('X-Tenant', ['a', 'b']);
        $request->headers->set('Authorization', 'Bearer secret');

        $attributes = $this->serve($request, new Response('', 200, ['X-Cache' => 'HIT', 'X-Other' => '1', 'Set-Cookie' => 'session=secret']))->getAttributes()->toArray();

        self::assertSame(['a', 'b'], $attributes['http.request.header.x-tenant']);
        self::assertSame(['REDACTED'], $attributes['http.request.header.authorization']);
        self::assertSame(['HIT'], $attributes['http.response.header.x-cache']);
        self::assertSame(['REDACTED'], $attributes['http.response.header.set-cookie']);
        self::assertArrayNotHasKey('http.request.header.x-missing', $attributes);
        self::assertArrayNotHasKey('http.response.header.x-other', $attributes);
    }

    public function testNonUtf8RequestBytesAreScrubbedOnlyOnTheSpan(): void
    {
        $this->subscriber = new OpenTelemetrySubscriber(capturedRequestHeaders: ['X-Tenant'], capturedResponseHeaders: ['X-Cache']);
        $request = Request::create('/');
        $request->server->set('REQUEST_URI', "/caf\xe9");
        $request->headers->set('User-Agent', "client-\xff");
        $request->headers->set('traceway-trace-id', "id-\x80");
        $request->headers->set('X-Tenant', ['café', "tenant-\xff"]);
        $response = new Response('', 200, ['X-Cache' => "hit-\x80"]);

        $attributes = $this->serve($request, $response)->getAttributes()->toArray();

        self::assertSame(mb_scrub("/caf\xe9", 'UTF-8'), $attributes['url.path']);
        self::assertSame(mb_scrub("client-\xff", 'UTF-8'), $attributes['user_agent.original']);
        self::assertSame(mb_scrub("id-\x80", 'UTF-8'), $attributes['traceway.distributed_trace_id']);
        self::assertSame(['café', mb_scrub("tenant-\xff", 'UTF-8')], $attributes['http.request.header.x-tenant']);
        self::assertSame([mb_scrub("hit-\x80", 'UTF-8')], $attributes['http.response.header.x-cache']);
        self::assertSame("client-\xff", $request->headers->get('User-Agent'));
        self::assertSame("hit-\x80", $response->headers->get('X-Cache'));
    }

    private function serve(Request $request, Response $response): SpanDataInterface
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onRoute(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $finish = new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $this->subscriber->onFinishRequestDetachScope($finish);
        $this->subscriber->onFinishRequestEndSpan($finish);
        $response->sendContent();
        $terminate = new TerminateEvent($kernel, $request, $response);
        $this->subscriber->onTerminateStart($terminate);
        $this->subscriber->onTerminate($terminate);

        $spans = $this->exporter->getSpans();

        return $spans[\count($spans) - 1];
    }

    public function testClientIpIsLeftOutOfThePeerAddressToo(): void
    {
        $this->subscriber = new OpenTelemetrySubscriber(recordClientIp: false);
        $request = Request::create('/', server: ['REMOTE_ADDR' => '203.0.113.7', 'REMOTE_PORT' => '5000', 'SERVER_PROTOCOL' => 'HTTP/1.37']);

        $attributes = $this->serve($request, new Response())->getAttributes()->toArray();
        self::assertStringNotContainsString('203.0.113.7', json_encode($attributes, \JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('network.protocol.version', $attributes, 'a version the client made up');
    }

    public function testAnErrorAfterTheResponseWasSentLeavesItsStatusCodeAlone(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $finish = new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $this->subscriber->onFinishRequestDetachScope($finish);
        $this->subscriber->onFinishRequestEndSpan($finish);
        $this->subscriber->onTerminateStart(new TerminateEvent($kernel, $request, new Response()));

        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new \RuntimeException('SMTP down')));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response(status: 500)));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response(status: 500)));

        $span = $this->exporter->getSpans()[0];
        self::assertSame(200, $span->getAttributes()->get('http.response.status_code'));
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame(\RuntimeException::class, $span->getAttributes()->get('error.type'));
    }

    public function testAMainRequestFreedWithoutTerminateIsExported(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()));
        $finish = new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
        $this->subscriber->onFinishRequestDetachScope($finish);
        $this->subscriber->onFinishRequestEndSpan($finish);
        self::assertCount(0, $this->exporter->getSpans());

        unset($request, $finish);
        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testAStreamThatFailsRecordsItsExceptionOnce(): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $failure = new \RuntimeException('client gone');
        $response = new StreamedResponse(static fn () => throw $failure);
        $this->subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $this->subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $this->subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        try {
            $response->sendContent();
            self::fail('The exception goes on.');
        } catch (\RuntimeException) {
        }

        $this->subscriber->onException(new ExceptionEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $failure));
        $this->subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response(status: 500)));

        self::assertCount(1, $this->exporter->getSpans()[0]->getEvents());
    }

    public function testAStreamOfAnUnsampledRequestStartsNoTracesOfItsOwn(): void
    {
        $exporter = new InMemoryExporter();
        Globals::reset();
        $dropRoots = new ParentBased(new AlwaysOffSampler());
        Globals::registerInitializer(static fn (Configurator $configurator) => $configurator->withTracerProvider(new TracerProvider(new SimpleSpanProcessor($exporter), $dropRoots)));
        $subscriber = new OpenTelemetrySubscriber();
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $isInTrace = null;
        $response = new StreamedResponse(static function () use (&$isInTrace): void {
            $isInTrace = Span::getCurrent()->getContext()->isValid();
        });
        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $response->sendContent();

        self::assertTrue($isInTrace, 'spans of the callback follow the decision made for the request');
    }

    public function testDroppedRequestsKeepSamplerAttributesAndSkipTheDistributedId(): void
    {
        $seen = [];
        $voter = $this->createMock(SamplingVoterInterface::class);
        $voter->expects(self::once())->method('vote')->willReturnCallback(static function (string $name, int $kind, AttributesInterface $attributes) use (&$seen): bool {
            $seen = $attributes->toArray();

            return false;
        });
        Globals::reset();
        $provider = new TracerProvider(new SimpleSpanProcessor($this->exporter), new PolicySampler(null, [$voter], 0));
        Globals::registerInitializer(static fn (Configurator $configurator) => $configurator->withTracerProvider($provider));
        $subscriber = new OpenTelemetrySubscriber(capturedRequestHeaders: ['X-Tenant', 'Authorization']);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/items?token=secret');
        $request->headers = new class(['X-Tenant' => 'tenant', 'Authorization' => 'secret', 'traceway-trace-id' => 'internal']) extends HeaderBag {
            public int $idReads = 0;

            public function get(string $key, ?string $default = null): ?string
            {
                if ('traceway-trace-id' === $key) {
                    ++$this->idReads;
                }

                return parent::get($key, $default);
            }
        };

        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        self::assertFalse(Span::getCurrent()->isRecording());
        self::assertTrue(Span::getCurrent()->getContext()->isValid());
        $response = new Response();
        $subscriber->onResponse(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response));
        $subscriber->onFinishRequestDetachScope(new FinishRequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, $response));

        self::assertSame('/items', $seen['url.path']);
        self::assertSame('token=REDACTED', $seen['url.query']);
        self::assertSame(['tenant'], $seen['http.request.header.x-tenant']);
        self::assertSame(['REDACTED'], $seen['http.request.header.authorization']);
        self::assertSame(0, $request->headers->idReads);
        self::assertNull(Context::storage()->scope());
        self::assertCount(0, $this->exporter->getSpans());
    }
}
