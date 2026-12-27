<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventDispatcher;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\Span as SdkSpan;
use OpenTelemetry\SemConv\Attributes\CodeAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\KernelEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\CallableName;
use Traceway\OpenTelemetryBundle\Util\ClassName;
use Traceway\OpenTelemetryBundle\Util\FragmentFailure;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;

/**
 * Splits the request span into the steps of the HTTP kernel:
 *
 *     GET /articles/{id}
 *     ├─ kernel.request
 *     ├─ kernel.controller
 *     ├─ kernel.controller_arguments
 *     ├─ ArticleController::show
 *     │  └─ SELECT article
 *     └─ kernel.response
 *
 * In controller mode only the controller gets an INTERNAL span, from the end of
 * kernel.controller_arguments to the next kernel event of the same request.
 * Full mode and diagnostic captures also trace the kernel events.
 *
 * Decorates event_dispatcher at priority 1: the profiler's TraceableEventDispatcher stays
 * on top in dev and keeps seeing every listener.
 */
final class TraceableEventDispatcher implements EventDispatcherInterface, ResetInterface
{
    use TracerAwareTrait;

    public const EVENT_ATTRIBUTE = 'kernel.event';

    /**
     * kernel.request is timed separately, once its listeners have started the request span.
     * kernel.finish_request and kernel.terminate are left out: the request span's scope is
     * detached during the former, so a span around it would be detached out of order, and
     * the latter runs with no active scope while the request span ends in its last listener.
     */
    private const STEP_EVENTS = [
        KernelEvents::CONTROLLER,
        KernelEvents::CONTROLLER_ARGUMENTS,
        KernelEvents::VIEW,
        KernelEvents::RESPONSE,
        KernelEvents::EXCEPTION,
    ];

    /**
     * The first of these to be dispatched for a request ends its controller span. Symfony 8.1.0
     * could skip kernel.response and kernel.finish_request when an exception listener set a
     * response, but kernel.exception is always dispatched in that case.
     */
    private const CONTROLLER_END_EVENTS = [
        KernelEvents::VIEW,
        KernelEvents::RESPONSE,
        KernelEvents::EXCEPTION,
        KernelEvents::FINISH_REQUEST,
    ];

    /** @var \WeakMap<Request, OpenSpan> */
    private \WeakMap $controllers;

    private readonly bool $traceEvents;

    /** @var array<int, array{Request, list<array{SpanInterface, \Throwable, int}>}> Failed steps, held until the request's final status is known. */
    private array $failures = [];

    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly string $tracerName = 'opentelemetry-symfony',
        private readonly int $errorStatusThreshold = 500,
        private readonly bool $onDemandOnly = false,
        string $mode = 'full',
        private readonly bool $captureKernelEvents = true,
    ) {
        $this->controllers = new \WeakMap();
        $this->traceEvents = !$onDemandOnly && 'full' === $mode;
    }

    /**
     * @template T of object
     *
     * @param T $event
     *
     * @return T
     */
    public function dispatch(object $event, ?string $eventName = null): object
    {
        $eventName ??= $event::class;

        if (!$event instanceof KernelEvent) {
            return $this->dispatcher->dispatch($event, $eventName);
        }

        if (0 !== \count($this->controllers) && \in_array($eventName, self::CONTROLLER_END_EVENTS, true)) {
            $this->endController($event);
        }

        // In controller mode, only argument resolution starts a span. A failed
        // controller still needs the later response, finish or terminate event.
        if (!$this->traceEvents && !$this->captureKernelEvents && [] === $this->failures && KernelEvents::CONTROLLER_ARGUMENTS !== $eventName) {
            return $this->dispatcher->dispatch($event, $eventName);
        }

        if ([] !== $this->failures) {
            if ($event instanceof TerminateEvent) {
                $this->settleFailures($event->getRequest(), $event->getResponse()->getStatusCode());
            } elseif ($event instanceof FinishRequestEvent) {
                $this->settleFailures($event->getRequest(), null);
            }
        }

        try {
            $this->dispatchKernel($event, $eventName);
        } catch (\Throwable $e) {
            // An exception listener failed. No response or finish event will follow.
            if ($event instanceof ExceptionEvent && [] !== $this->failures) {
                $this->settleFailures($event->getRequest(), null);
            }

            throw $e;
        }

        // A response listener may still replace the error page or change its status.
        if ([] !== $this->failures && $event instanceof ResponseEvent) {
            $this->settleFailures($event->getRequest(), $event->getResponse()->getStatusCode());
        }

        return $event;
    }

    private function dispatchKernel(KernelEvent $event, string $eventName): void
    {
        // Diagnostics authorizes captures during kernel.request. Only time that event
        // when full tracing is enabled or a capture could start in one of its listeners.
        if (KernelEvents::REQUEST === $eventName && ($this->traceEvents || $this->captureKernelEvents) && $this->isEnabled()) {
            $this->dispatchRequest($event);

            return;
        }

        if (!\in_array($eventName, self::STEP_EVENTS, true)) {
            $this->dispatcher->dispatch($event, $eventName);

            return;
        }

        $traceEvent = $this->traceEvents || ($this->captureKernelEvents && Capture::current()?->kernel);
        $parent = $traceEvent && $this->isEnabled() ? self::parentContext() : null;
        if (null !== $parent) {
            $this->dispatchStep($event, $eventName, $parent);
        } else {
            $this->dispatcher->dispatch($event, $eventName);
        }

        if (!$event instanceof ControllerArgumentsEvent) {
            return;
        }

        // A traced step restores its parent on exit. In controller mode this is the
        // first point at which we need a tracer or a sampling decision.
        if (!$traceEvent && !$this->onDemandOnly && $this->isEnabled()) {
            $parent = self::parentContext();
        }
        if (null !== $parent) {
            $this->startController($event, $parent);
        }
    }

    /** @param non-empty-string $eventName */
    private function dispatchStep(KernelEvent $event, string $eventName, ContextInterface $parent): void
    {
        $span = $this->getTracer()->spanBuilder($eventName)
            ->setParent($parent)
            ->setAttribute(self::EVENT_ATTRIBUTE, $eventName)
            ->startSpan();
        $step = OpenSpan::activate($this, $span, parent: $parent);

        try {
            $this->dispatcher->dispatch($event, $eventName);
        } catch (\Throwable $e) {
            $this->holdFailure($event->getRequest(), $step->release(), $e);

            // Nothing handles an exception thrown while handling one, so no response follows and no other span records it.
            if ($event instanceof ExceptionEvent) {
                SpanFailure::recordException($span, $e);
            }

            throw $e;
        }

        $step->end();
    }

    private static function parentContext(): ?ContextInterface
    {
        $parent = Context::getCurrent();
        $span = Span::fromContext($parent);

        return $span->getContext()->isValid() && !SampledOut::is($span) ? $parent : null;
    }

    /**
     * The request span is started by a kernel.request listener (OpenTelemetrySubscriber), so
     * there is no parent before this event runs. Its span is created afterwards, under the
     * request span, from the time the event started. Spans opened by its listeners (a database
     * query from the firewall, say) are therefore children of the request span, not of this one.
     */
    private function dispatchRequest(KernelEvent $event): void
    {
        $start = Clock::getDefault()->now();
        $exception = null;

        try {
            $this->dispatcher->dispatch($event, KernelEvents::REQUEST);
        } catch (\Throwable $e) {
            $exception = $e;

            throw $e;
        } finally {
            $this->recordRequestSpan($event, $start, $exception);
        }
    }

    private function recordRequestSpan(KernelEvent $event, int $start, ?\Throwable $exception): void
    {
        if ((!$this->traceEvents && !Capture::current()?->kernel) || null === ($parent = self::parentContext())) {
            return;
        }

        // A sub-request's span is started during the event, and a main one from PHP's own clock.
        // The SDK exposes its start time directly, avoiding a snapshot of the request attributes.
        $parentSpan = Span::fromContext($parent);
        if ($parentSpan instanceof SdkSpan) {
            $start = max($start, $parentSpan->getStartEpochNanos());
        } elseif ($parentSpan instanceof ReadableSpanInterface) {
            $start = max($start, $parentSpan->toSpanData()->getStartEpochNanos());
        }

        $span = $this->getTracer()->spanBuilder(KernelEvents::REQUEST)
            ->setParent($parent)
            ->setStartTimestamp($start)
            ->setAttribute(self::EVENT_ATTRIBUTE, KernelEvents::REQUEST)
            ->startSpan();

        if (null !== $exception) {
            $this->holdFailure($event->getRequest(), $span, $exception);

            return;
        }

        $span->end();
    }

    /**
     * Opens the controller span once its arguments are resolved: HttpKernel calls the
     * controller right after this event. The span stays active while it runs, so the queries
     * and calls it makes are its children.
     */
    private function startController(ControllerArgumentsEvent $event, ContextInterface $parent): void
    {
        $callableName = CallableName::full($event->getController());
        $span = $this->getTracer()->spanBuilder(ClassName::short($callableName))
            ->setParent($parent)
            ->setAttribute(CodeAttributes::CODE_FUNCTION_NAME, $callableName)
            ->startSpan();

        $this->controllers[$event->getRequest()] = OpenSpan::activate($this, $span, parent: $parent);
    }

    private function endController(KernelEvent $event): void
    {
        $request = $event->getRequest();
        $controller = $this->controllers[$request] ?? null;
        if (null === $controller || ($event instanceof ExceptionEvent && FragmentFailure::isReportedBy($event))) {
            return;
        }
        unset($this->controllers[$request]);

        if ($event instanceof ExceptionEvent) {
            $this->holdFailure($request, $controller->release(), $event->getThrowable());

            return;
        }

        // Still open here only when an exception left the kernel, which then reaches the caller and not this event.
        if ($event instanceof FinishRequestEvent) {
            $controller->span->setAttribute(ErrorAttributes::ERROR_TYPE, ErrorAttributes::ERROR_TYPE_VALUE_OTHER);
            $controller->span->setStatus(StatusCode::STATUS_ERROR, 'The controller did not return a response');
        }

        $controller->end();
    }

    /** A span status cannot be taken back, and a listener may still turn the exception into a 403 or a 409. */
    private function holdFailure(Request $request, SpanInterface $span, \Throwable $exception): void
    {
        $id = spl_object_id($request);
        $this->failures[$id] ??= [$request, []];
        $this->failures[$id][1][] = [$span, $exception, Clock::getDefault()->now()];
    }

    /**
     * Ends the steps an exception escaped from, failed only when the request is: a 404 or 403 is an expected outcome.
     *
     * @param int|null $statusCode null when the request ended without a response
     */
    private function settleFailures(Request $request, ?int $statusCode): void
    {
        $id = spl_object_id($request);
        [, $failures] = $this->failures[$id] ?? [$request, []];
        unset($this->failures[$id]);

        foreach ($failures as [$span, $exception, $endedAt]) {
            $status = $statusCode ?? ($exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : $this->errorStatusThreshold);
            if ($status >= $this->errorStatusThreshold) {
                SpanFailure::mark($span, $exception);
            }
            $span->end($endedAt);
        }
    }

    public function __destruct()
    {
        $this->drain();
    }

    private function drain(): void
    {
        foreach ($this->failures as [$request]) {
            $this->settleFailures($request, null);
        }
        OpenSpan::drain($this);
    }

    public function reset(): void
    {
        $this->resetTracer();
        $this->drain();
        if (0 !== \count($this->controllers)) {
            $this->controllers = new \WeakMap();
        }

        // Decoration moves the inner service's kernel.reset tag to this service, which then answers for both.
        if ($this->dispatcher instanceof ResetInterface) {
            $this->dispatcher->reset();
        }
    }

    /**
     * Symfony 8.2 tags event_dispatcher with a shutdown-only kernel.reset calling shutdown(), with
     * on_invalid: ignore; decoration moves it here, and __call is invisible to method_exists().
     */
    public function shutdown(): void
    {
        if (method_exists($this->dispatcher, 'shutdown')) {
            $this->dispatcher->shutdown();
        }
    }

    /**
     * In prod, RegisterListenersPass registers lazy `[Closure, 'method']` listeners on the
     * outermost dispatcher, which this service is; they are not callables, hence the array type,
     * as on Symfony's own dispatchers.
     *
     * @param callable|array{0: \Closure|object|string, 1?: string} $listener
     */
    public function addListener(string $eventName, callable|array $listener, int $priority = 0): void
    {
        $this->dispatcher->addListener($eventName, $listener, $priority); // @phpstan-ignore argument.type
    }

    public function addSubscriber(EventSubscriberInterface $subscriber): void
    {
        $this->dispatcher->addSubscriber($subscriber);
    }

    /** @param callable|array{0: \Closure|object|string, 1?: string} $listener */
    public function removeListener(string $eventName, callable|array $listener): void
    {
        $this->dispatcher->removeListener($eventName, $listener); // @phpstan-ignore argument.type
    }

    public function removeSubscriber(EventSubscriberInterface $subscriber): void
    {
        $this->dispatcher->removeSubscriber($subscriber);
    }

    public function getListeners(?string $eventName = null): array
    {
        return $this->dispatcher->getListeners($eventName);
    }

    /** @param callable|array{0: \Closure|object|string, 1?: string} $listener */
    public function getListenerPriority(string $eventName, callable|array $listener): ?int
    {
        return $this->dispatcher->getListenerPriority($eventName, $listener); // @phpstan-ignore argument.type
    }

    public function hasListeners(?string $eventName = null): bool
    {
        return $this->dispatcher->hasListeners($eventName);
    }

    /**
     * Forwards the decorated dispatcher's own methods, as Symfony's TraceableEventDispatcher does.
     *
     * @param array<mixed> $arguments
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->dispatcher->{$method}(...$arguments);
    }
}
