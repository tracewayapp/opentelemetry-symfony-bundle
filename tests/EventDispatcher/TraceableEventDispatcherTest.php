<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\EventDispatcher;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Common\Time\ClockInterface;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerReference;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Fragment\InlineFragmentRenderer;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\EventDispatcher\Event;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\EventDispatcher\TraceableEventDispatcher;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\ArticleController;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\FailingFragment;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\ResettableEventDispatcher;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

/**
 * Runs a real HttpKernel with the bundle's request subscriber, as an application does.
 */
final class TraceableEventDispatcherTest extends TestCase
{
    use OTelTestTrait;

    private EventDispatcher $inner;
    private TraceableEventDispatcher $dispatcher;
    private HttpKernel $kernel;

    protected function setUp(): void
    {
        $this->setUpOTel();
        $this->inner = new EventDispatcher();
        $this->inner->addSubscriber(new OpenTelemetrySubscriber(excludedPaths: ['/health']));
        $this->configureKernel();
    }

    private function configureKernel(string $mode = 'full', bool $captureKernelEvents = false, bool $onDemandOnly = false): void
    {
        $this->dispatcher = new TraceableEventDispatcher($this->inner, onDemandOnly: $onDemandOnly, mode: $mode, captureKernelEvents: $captureKernelEvents);
        $this->kernel = new HttpKernel($this->dispatcher, new ControllerResolver(), new RequestStack(), new ArgumentResolver());
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testEachKernelStepAndTheControllerGetASpanUnderTheRequestSpan(): void
    {
        $this->handle([new ArticleController(), 'show']);

        self::assertSame(
            ['kernel.request', 'kernel.controller', 'kernel.controller_arguments', 'SELECT article', 'ArticleController::show', 'kernel.response', 'GET'],
            $this->spanNames(),
        );

        $root = $this->span('GET');
        foreach (['kernel.request', 'kernel.controller', 'kernel.controller_arguments', 'ArticleController::show', 'kernel.response'] as $name) {
            self::assertSame($root->getSpanId(), $this->span($name)->getParentSpanId(), $name.' is a child of the request span');
            self::assertSame(SpanKind::KIND_INTERNAL, $this->span($name)->getKind());
        }

        self::assertSame($this->span('ArticleController::show')->getSpanId(), $this->span('SELECT article')->getParentSpanId(), 'the controller span is active while the controller runs');
        self::assertSame('kernel.controller', $this->span('kernel.controller')->getAttributes()->get(TraceableEventDispatcher::EVENT_ATTRIBUTE));
        self::assertSame(ArticleController::class.'::show', $this->span('ArticleController::show')->getAttributes()->get('code.function.name'));
        self::assertNull(Context::storage()->scope(), 'no scope outlives the request');
    }

    public function testControllerModeTracesTheFinalCallableAndLeavesListenersUnderTheRequest(): void
    {
        $this->configureKernel('controller');
        $tracer = Globals::tracerProvider()->getTracer('test');
        $this->inner->addListener(KernelEvents::CONTROLLER_ARGUMENTS, static function (ControllerArgumentsEvent $event) use ($tracer): void {
            $tracer->spanBuilder('resolve')->startSpan()->end();
            $event->setController([new ArticleController(), 'show']);
        }, -1024);
        $this->inner->addListener(KernelEvents::RESPONSE, static fn () => $tracer->spanBuilder('session')->startSpan()->end());

        $response = $this->handle(static fn () => throw new \LogicException('replaced by a listener'));

        self::assertSame('article', $response->getContent());
        self::assertSame(['resolve', 'SELECT article', 'ArticleController::show', 'session', 'GET'], $this->spanNames());
        $root = $this->span('GET');
        $controller = $this->span('ArticleController::show');
        self::assertSame(SpanKind::KIND_SERVER, $root->getKind());
        self::assertSame(SpanKind::KIND_INTERNAL, $controller->getKind());
        self::assertSame(ArticleController::class.'::show', $controller->getAttributes()->get('code.function.name'));
        self::assertSame($root->getSpanId(), $this->span('resolve')->getParentSpanId());
        self::assertSame($root->getSpanId(), $controller->getParentSpanId());
        self::assertSame($root->getSpanId(), $this->span('session')->getParentSpanId());
        self::assertSame($controller->getSpanId(), $this->span('SELECT article')->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }

    public function testControllerModeSkipsEarlyResponsesAndFailedArgumentResolution(): void
    {
        $this->configureKernel('controller');
        $this->inner->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            if ('/early' === $event->getRequest()->getPathInfo()) {
                $event->setResponse(new Response('', 204));
            }
        });
        $this->inner->addListener(KernelEvents::CONTROLLER_ARGUMENTS, static fn () => throw new NotFoundHttpException());
        $this->inner->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 404)));

        self::assertSame(204, $this->handle(new ArticleController(), '/early')->getStatusCode());
        self::assertSame(404, $this->handle(new ArticleController())->getStatusCode());
        self::assertSame(['GET', 'GET'], $this->spanNames());
        self::assertNull(Context::storage()->scope());
    }

    public function testControllerModeRestoresTheCallingControllerAfterAForward(): void
    {
        $this->configureKernel('controller');
        $kernel = $this->kernel;
        $this->handle(static function (Request $request) use ($kernel): Response {
            $forward = $request->duplicate(null, null, ['_controller' => new ArticleController()]);
            $response = $kernel->handle($forward, HttpKernelInterface::SUB_REQUEST);
            Globals::tracerProvider()->getTracer('test')->spanBuilder('after forward')->startSpan()->end();

            return $response;
        });

        self::assertSame(['SELECT article', 'ArticleController::__invoke', 'GET', 'after forward', 'closure', 'GET'], $this->spanNames());
        [$query, $inner, $subRequest, $after, $outer, $request] = $this->exporter->getSpans();
        self::assertSame($request->getSpanId(), $outer->getParentSpanId());
        self::assertSame($outer->getSpanId(), $subRequest->getParentSpanId());
        self::assertSame($subRequest->getSpanId(), $inner->getParentSpanId());
        self::assertSame($inner->getSpanId(), $query->getParentSpanId());
        self::assertSame($outer->getSpanId(), $after->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }

    public function testControllerModeEndsBeforeAStreamResumesTheRequest(): void
    {
        $this->configureKernel('controller');
        $request = Request::create('/stream');
        $request->attributes->set('_controller', static fn () => new StreamedResponse(static function (): void {
            Globals::tracerProvider()->getTracer('test')->spanBuilder('stream')->startSpan()->end();
        }));

        $response = $this->kernel->handle($request);
        self::assertSame(['closure'], $this->spanNames());
        self::assertNull(Context::storage()->scope());
        $response->sendContent();
        $this->kernel->terminate($request, $response);

        self::assertSame(['closure', 'stream', 'GET'], $this->spanNames());
        self::assertSame($this->span('GET')->getSpanId(), $this->span('stream')->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }

    public function testControllerModeLeavesViewRenderingUnderTheRequest(): void
    {
        $this->configureKernel('controller');
        $this->inner->addListener(KernelEvents::VIEW, static function (ViewEvent $event): void {
            Globals::tracerProvider()->getTracer('test')->spanBuilder('render')->startSpan()->end();
            $event->setResponse(new Response());
        });

        $this->handle(static fn (): array => []);

        self::assertSame(['closure', 'render', 'GET'], $this->spanNames());
        self::assertSame($this->span('GET')->getSpanId(), $this->span('render')->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }

    public function testControllerModeLeavesAnUnsampledParentActive(): void
    {
        $this->configureKernel('controller');
        $request = Request::create('/');
        $request->headers->set('traceparent', '00-0123456789abcdef0123456789abcdef-0123456789abcdef-00');
        $request->attributes->set('_controller', static function (Request $request): Response {
            self::assertSame($request->attributes->get('parent'), Span::getCurrent());

            return new Response();
        });
        $this->inner->addListener(KernelEvents::REQUEST, static fn (RequestEvent $event) => $event->getRequest()->attributes->set('parent', Span::getCurrent()));

        $this->kernel->terminate($request, $this->kernel->handle($request));

        self::assertSame([], $this->spanNames());
        self::assertNull(Context::storage()->scope());
    }

    /** @return iterable<string, array{bool, list<string>}> */
    public static function diagnosticModes(): iterable
    {
        yield 'controller mode' => [false, ['closure', 'GET']];
        yield 'kernel disabled' => [true, ['GET']];
    }

    /** @param list<string> $ordinary */
    #[DataProvider('diagnosticModes')]
    public function testDiagnosticsEnablesFullTracingForOneRequest(bool $onDemandOnly, array $ordinary): void
    {
        $this->configureKernel('controller', captureKernelEvents: true, onDemandOnly: $onDemandOnly);
        $this->inner->addListener(KernelEvents::REQUEST, static function (RequestEvent $event): void {
            if ('/capture' === $event->getRequest()->getPathInfo()) {
                (new Capture(true, false, null, 0))->attach(Span::getCurrent());
            }
        }, 240);
        $controller = static fn (): Response => new Response();

        $this->handle($controller, '/capture');
        self::assertSame(['kernel.request', 'kernel.controller', 'kernel.controller_arguments', 'closure', 'kernel.response', 'GET'], $this->spanNames());
        $this->exporter->getStorage()->exchangeArray([]);
        $this->handle($controller, '/ordinary');
        self::assertSame($ordinary, $this->spanNames());
        self::assertNull(Context::storage()->scope());
    }

    public function testRequestSpanCoversTheWholeEventFromItsStart(): void
    {
        $original = Clock::getDefault();
        $clock = new class implements ClockInterface {
            public int $time = 1_000_005_000_000;

            public function now(): int
            {
                return $this->time;
            }
        };
        $this->inner->addListener(KernelEvents::REQUEST, static function (RequestEvent $event) use ($clock): void {
            // The request arrived five milliseconds before dispatch. Its first listener takes two.
            $event->getRequest()->server->set('REQUEST_TIME_FLOAT', 1000.0);
            $clock->time += 2_000_000;
        }, 512);
        Clock::setDefault($clock);
        try {
            $this->handle([new ArticleController(), 'show']);
        } finally {
            Clock::setDefault($original);
        }

        $event = $this->span('kernel.request');
        self::assertSame(1_000_000_000_000, $this->span('GET')->getStartEpochNanos());
        self::assertSame(1_000_005_000_000, $event->getStartEpochNanos());
        self::assertSame(2_000_000, $event->getEndEpochNanos() - $event->getStartEpochNanos(), 'includes the listeners that ran before the request span existed');
    }

    public function testSpansFromRequestListenersBelongToTheRequestSpanAndOtherEventsToTheirOwn(): void
    {
        $tracer = Globals::tracerProvider()->getTracer('test');
        $this->inner->addListener(KernelEvents::REQUEST, static fn () => $tracer->spanBuilder('SELECT user')->startSpan()->end());
        $this->inner->addListener(KernelEvents::RESPONSE, static fn () => $tracer->spanBuilder('UPDATE session')->startSpan()->end());

        $this->handle([new ArticleController(), 'show']);

        self::assertSame($this->span('GET')->getSpanId(), $this->span('SELECT user')->getParentSpanId(), 'kernel.request has no span of its own while it runs');
        self::assertSame($this->span('kernel.response')->getSpanId(), $this->span('UPDATE session')->getParentSpanId());
    }

    public function testViewEndsTheControllerSpanAndGetsItsOwn(): void
    {
        $this->inner->addListener(KernelEvents::VIEW, static fn (ViewEvent $event) => $event->setResponse(new Response()));

        $this->handle(static fn (): string => 'not a response');

        $controller = $this->span('closure');
        $view = $this->span('kernel.view');
        self::assertSame($this->span('GET')->getSpanId(), $view->getParentSpanId());
        self::assertLessThanOrEqual($view->getStartEpochNanos(), $controller->getEndEpochNanos());
    }

    public function testSubRequestStepsNestUnderTheSubRequestSpan(): void
    {
        $kernel = $this->kernel;
        $this->handle(static function () use ($kernel): Response {
            $request = Request::create('/fragment');
            $request->attributes->set('_controller', [new ArticleController(), 'show']);

            return $kernel->handle($request, HttpKernelInterface::SUB_REQUEST);
        });

        $spans = $this->exporter->getSpans();
        $byName = static fn (string $name): array => array_values(array_filter($spans, static fn (SpanDataInterface $span): bool => $span->getName() === $name));

        [$subRequest, $mainRequest] = $byName('GET');
        [$mainRequestEvent, $subRequestEvent] = $byName('kernel.request'); // spans are exported as they end
        self::assertSame(SpanKind::KIND_INTERNAL, $subRequest->getKind());
        self::assertSame($this->span('closure')->getSpanId(), $subRequest->getParentSpanId(), 'the sub-request runs inside the main controller');
        self::assertSame($subRequest->getSpanId(), $subRequestEvent->getParentSpanId());
        self::assertSame($mainRequest->getSpanId(), $mainRequestEvent->getParentSpanId());
        self::assertGreaterThanOrEqual($subRequest->getStartEpochNanos(), $subRequestEvent->getStartEpochNanos(), 'never starts before its parent');
        self::assertSame($subRequest->getSpanId(), $this->span('ArticleController::show')->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }

    /** @return iterable<string, array{string}> */
    public static function tracingModes(): iterable
    {
        yield 'full' => ['full'];
        yield 'controller' => ['controller'];
    }

    #[DataProvider('tracingModes')]
    public function testExcludedPathGetsNoSpans(string $mode): void
    {
        $this->configureKernel($mode);
        $response = $this->handle([new ArticleController(), 'show'], '/health');

        self::assertSame('article', $response->getContent());
        self::assertSame(['SELECT article'], $this->spanNames(), 'only the query, as its own trace: no kernel span without a request span');
    }

    public function testDelegatesWhenTracingIsDisabled(): void
    {
        Globals::reset();

        $response = $this->handle([new ArticleController(), 'show']);

        self::assertSame('article', $response->getContent());
        self::assertSame([], $this->spanNames());
        self::assertNull(Context::storage()->scope());
    }

    public function testOtherEventsAreDispatchedUntraced(): void
    {
        $calls = [];
        $this->inner->addListener('app.event', static function () use (&$calls): void { $calls[] = 'app.event'; });
        $this->inner->addListener(KernelEvents::FINISH_REQUEST, static function () use (&$calls): void { $calls[] = 'finish'; });
        $root = Globals::tracerProvider()->getTracer('test')->spanBuilder('root')->startSpan();
        $scope = $root->activate();

        $event = new Event();
        self::assertSame($event, $this->dispatcher->dispatch($event, 'app.event'));
        $this->dispatcher->dispatch(new FinishRequestEvent($this->kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST), KernelEvents::FINISH_REQUEST);

        $scope->detach();
        $root->end();
        self::assertSame(['app.event', 'finish'], $calls);
        self::assertSame(['root'], $this->spanNames());
    }

    public function testFailingRequestListenerMarksTheRequestEventSpan(): void
    {
        $this->inner->addListener(KernelEvents::REQUEST, static fn () => throw new \RuntimeException('database down'));
        $this->inner->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 500)));

        $this->handle([new ArticleController(), 'show']);

        $span = $this->span('kernel.request');
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame(\RuntimeException::class, $span->getAttributes()->get('error.type'));
        self::assertSame($this->span('GET')->getSpanId(), $span->getParentSpanId());
        self::assertSame($this->span('GET')->getSpanId(), $this->span('kernel.exception')->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }

    public function testClientErrorsDoNotMarkTheirStepAsFailed(): void
    {
        $this->inner->addListener(KernelEvents::REQUEST, static fn () => throw new NotFoundHttpException('No route found'));
        $this->inner->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 404)));

        $this->handle([new ArticleController(), 'show']);

        self::assertSame(StatusCode::STATUS_UNSET, $this->span('kernel.request')->getStatus()->getCode(), 'a 404 is the expected answer, as on the request span');
    }

    public function testFailingControllerMarksItsSpanAndEndsItOnKernelException(): void
    {
        $this->inner->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 500)));

        $this->handle(static fn () => throw new \LogicException('bug'));

        $controller = $this->span('closure');
        self::assertSame(StatusCode::STATUS_ERROR, $controller->getStatus()->getCode());
        self::assertSame(\LogicException::class, $controller->getAttributes()->get('error.type'));
        self::assertCount(0, $controller->getEvents(), 'the request span records the exception, once');
        self::assertCount(1, $this->span('GET')->getEvents());
        self::assertSame($this->span('GET')->getSpanId(), $this->span('kernel.exception')->getParentSpanId(), 'the controller span is closed before the exception is handled');
        self::assertNull(Context::storage()->scope());
    }

    public function testAnExceptionTurnedIntoAClientErrorDoesNotMarkItsStep(): void
    {
        $this->inner->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 409)));

        $this->handle(static fn () => throw new \DomainException('out of stock'));

        $controller = $this->span('closure');
        self::assertSame(StatusCode::STATUS_UNSET, $controller->getStatus()->getCode());
        self::assertNull($controller->getAttributes()->get('error.type'));
        self::assertLessThanOrEqual($this->span('kernel.exception')->getStartEpochNanos(), $controller->getEndEpochNanos(), 'it ends when the exception left it, not when its status was settled');
    }

    #[DataProvider('tracingModes')]
    public function testAResponseListenerCanRecoverFromAControllerFailure(string $mode): void
    {
        $this->configureKernel($mode);
        $this->inner->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 500)));
        $this->inner->addListener(KernelEvents::RESPONSE, static fn (ResponseEvent $event) => $event->setResponse(new Response('', 409)));

        $response = $this->handle(static fn () => throw new \DomainException('out of stock'));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(StatusCode::STATUS_UNSET, $this->span('closure')->getStatus()->getCode());
        self::assertNull($this->span('closure')->getAttributes()->get('error.type'));
        self::assertSame(StatusCode::STATUS_UNSET, $this->span('GET')->getStatus()->getCode());
        self::assertNull(Context::storage()->scope());
    }

    public function testControllerModeReleasesFailuresAndRequestsInAWorker(): void
    {
        $this->configureKernel('controller');
        $this->inner->addListener(KernelEvents::EXCEPTION, static fn (ExceptionEvent $event) => $event->setResponse(new Response('', 500)));
        $request = Request::create('/error');
        $request->attributes->set('_controller', static fn () => throw new \LogicException('bug'));
        $weak = \WeakReference::create($request);

        $this->kernel->terminate($request, $this->kernel->handle($request));
        unset($request);

        self::assertNull($weak->get());
        self::assertSame(['closure', 'GET'], $this->spanNames());
        self::assertSame(StatusCode::STATUS_ERROR, $this->span('closure')->getStatus()->getCode());
        self::assertSame(\LogicException::class, $this->span('closure')->getAttributes()->get('error.type'));
        self::assertCount(0, $this->span('closure')->getEvents());
        self::assertCount(1, $this->span('GET')->getEvents());
        self::assertNull(Context::storage()->scope());
    }

    public static function abortedControllers(): iterable
    {
        yield 'dispatcher destroyed' => [null, StatusCode::STATUS_ERROR];
        yield 'request finished without a response' => [KernelEvents::FINISH_REQUEST, StatusCode::STATUS_ERROR];
        yield 'request terminated with a client error' => [KernelEvents::TERMINATE, StatusCode::STATUS_UNSET];
    }

    #[DataProvider('abortedControllers')]
    public function testAControllerFailureIsSettledEvenWithoutAResponseEvent(?string $event, string $expected): void
    {
        $root = Globals::tracerProvider()->getTracer('test')->spanBuilder('root')->startSpan();
        $scope = $root->activate();
        try {
            $dispatcher = new TraceableEventDispatcher(new EventDispatcher(), mode: 'controller');
            $request = Request::create('/');
            $type = HttpKernelInterface::MAIN_REQUEST;
            $controller = new ControllerEvent($this->kernel, new ArticleController(), $request, $type);
            $dispatcher->dispatch(new ControllerArgumentsEvent($this->kernel, $controller, [], $request, $type), KernelEvents::CONTROLLER_ARGUMENTS);
            $dispatcher->dispatch(new ExceptionEvent($this->kernel, $request, $type, new \LogicException()), KernelEvents::EXCEPTION);
            self::assertSame([], $this->spanNames(), 'the response status is still unknown');

            if (KernelEvents::FINISH_REQUEST === $event) {
                $dispatcher->dispatch(new FinishRequestEvent($this->kernel, $request, $type), $event);
            } elseif (KernelEvents::TERMINATE === $event) {
                $dispatcher->dispatch(new TerminateEvent($this->kernel, $request, new Response('', 409)), $event);
            } else {
                unset($dispatcher);
            }

            self::assertSame($expected, $this->span('ArticleController::__invoke')->getStatus()->getCode());
            self::assertSame($root, Span::getCurrent());
        } finally {
            $scope->detach();
            $root->end();
        }
    }

    #[DataProvider('tracingModes')]
    public function testAFailingExceptionListenerSettlesEveryHeldStep(string $mode): void
    {
        $this->configureKernel($mode);
        $this->inner->addListener(KernelEvents::EXCEPTION, static fn () => throw new \RuntimeException('handler down'));

        try {
            $this->handle(static fn () => throw new \LogicException('bug'));
            self::fail('the exception reaches the caller');
        } catch (\RuntimeException) {
        }

        self::assertSame(\LogicException::class, $this->span('closure')->getAttributes()->get('error.type'));
        if ('full' === $mode) {
            self::assertSame(\RuntimeException::class, $this->span('kernel.exception')->getAttributes()->get('error.type'));
            self::assertCount(1, $this->span('kernel.exception')->getEvents(), 'no other span sees this exception');
        } else {
            self::assertSame(['closure'], $this->spanNames());
        }

        // The kernel skips kernel.finish_request here; a worker resets the subscriber before the next request.
        OpenSpan::closeAll();
    }

    #[DataProvider('tracingModes')]
    public function testAnIgnoredFragmentErrorLeavesTheRunningControllerAlone(string $mode): void
    {
        $this->configureKernel($mode);
        $stack = new RequestStack();
        $kernel = new HttpKernel($this->dispatcher, new ControllerResolver(), $stack, new ArgumentResolver());
        $renderer = new InlineFragmentRenderer($kernel, $this->dispatcher);
        $tracer = Globals::tracerProvider()->getTracer('test');

        $request = Request::create('/page');
        $request->attributes->set('_controller', static function (Request $request) use ($renderer, $tracer): Response {
            $renderer->render(new ControllerReference(FailingFragment::class.'::render'), $request, ['ignore_errors' => true]);
            $tracer->spanBuilder('later query')->startSpan()->end();

            return new Response('page');
        });
        $kernel->terminate($request, $kernel->handle($request));

        $controller = $this->span('closure');
        self::assertSame(StatusCode::STATUS_UNSET, $controller->getStatus()->getCode(), 'the page was returned with a 200');
        self::assertSame($controller->getSpanId(), $this->span('later query')->getParentSpanId());
        self::assertSame(StatusCode::STATUS_ERROR, $this->span('FailingFragment::render')->getStatus()->getCode());
        self::assertNull(Context::storage()->scope());
    }

    #[DataProvider('tracingModes')]
    public function testUncaughtControllerExceptionEndsItsSpanOnFinishRequest(string $mode): void
    {
        $this->configureKernel($mode);
        try {
            $this->handle(static fn () => throw new \LogicException('bug'), catch: false);
            self::fail('the exception reaches the caller');
        } catch (\LogicException) {
        }

        self::assertTrue($this->span('closure')->hasEnded());
        self::assertNull(Context::storage()->scope(), 'kernel.finish_request closed the controller scope before the request scope');
    }

    #[DataProvider('tracingModes')]
    public function testResetEndsAndDetachesTheControllerOfAnAbortedRequest(string $mode): void
    {
        $this->configureKernel($mode);
        $root = Globals::tracerProvider()->getTracer('test')->spanBuilder('root')->startSpan();
        $rootScope = $root->activate();

        try {
            $request = Request::create('/');
            $controllerEvent = new ControllerEvent($this->kernel, [new ArticleController(), 'show'], $request, HttpKernelInterface::MAIN_REQUEST);
            $this->dispatcher->dispatch(new ControllerArgumentsEvent($this->kernel, $controllerEvent, [], $request, HttpKernelInterface::MAIN_REQUEST), KernelEvents::CONTROLLER_ARGUMENTS);
            self::assertNotSame($root->getContext()->getSpanId(), Span::getCurrent()->getContext()->getSpanId(), 'the controller span is active');

            $this->dispatcher->reset();

            self::assertSame($root->getContext()->getSpanId(), Span::getCurrent()->getContext()->getSpanId(), 'the controller scope is detached');
            self::assertTrue($this->span('ArticleController::show')->hasEnded());
        } finally {
            $rootScope->detach();
            $root->end();
        }
    }

    public function testResetAlsoResetsTheDecoratedDispatcher(): void
    {
        $inner = new ResettableEventDispatcher();

        (new TraceableEventDispatcher($inner))->reset();

        self::assertSame(1, $inner->resets);
    }

    public function testShutdownIsForwardedToTheDecoratedDispatcher(): void
    {
        $inner = new ResettableEventDispatcher();

        (new TraceableEventDispatcher($inner))->shutdown();

        self::assertSame(1, $inner->shutdowns);
    }

    public function testShutdownIsANoOpWhenTheDecoratedDispatcherHasNone(): void
    {
        $this->expectNotToPerformAssertions();

        (new TraceableEventDispatcher(new EventDispatcher()))->shutdown();
    }

    public function testListenerManagementIsDelegated(): void
    {
        $service = new ArticleController();
        // How RegisterListenersPass registers a listener in prod: not a callable.
        $lazy = [static fn (): ArticleController => $service, 'show'];

        $this->dispatcher->addListener('app.event', $lazy, 8);

        self::assertTrue($this->dispatcher->hasListeners('app.event'));
        self::assertSame(8, $this->dispatcher->getListenerPriority('app.event', $lazy));
        self::assertCount(1, $this->dispatcher->getListeners('app.event'));
        self::assertSame($this->inner->getListeners(), $this->dispatcher->getListeners());

        $this->dispatcher->removeListener('app.event', $lazy);
        self::assertFalse($this->dispatcher->hasListeners('app.event'));

        $subscriber = new OpenTelemetrySubscriber();
        $this->dispatcher->addSubscriber($subscriber);
        $this->dispatcher->removeSubscriber($subscriber);
        self::assertCount(1, $this->inner->getListeners(KernelEvents::RESPONSE), 'only the subscriber from setUp is left');
    }

    public function testUnknownMethodsReachTheDecoratedDispatcher(): void
    {
        $dispatcher = new TraceableEventDispatcher(new ResettableEventDispatcher());

        self::assertSame('inner', $dispatcher->ownMethod());
    }

    private function handle(callable $controller, string $path = '/articles/1', bool $catch = true): Response
    {
        $request = Request::create($path);
        $request->attributes->set('_controller', $controller);

        $response = $this->kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, $catch);
        $this->kernel->terminate($request, $response);

        return $response;
    }

    /** @return list<string> */
    private function spanNames(): array
    {
        return array_map(static fn (SpanDataInterface $span): string => $span->getName(), $this->exporter->getSpans());
    }

    private function span(string $name): SpanDataInterface
    {
        foreach ($this->exporter->getSpans() as $span) {
            if ($span->getName() === $name) {
                return $span;
            }
        }

        self::fail(\sprintf('No "%s" span among: %s', $name, implode(', ', $this->spanNames())));
    }
}
