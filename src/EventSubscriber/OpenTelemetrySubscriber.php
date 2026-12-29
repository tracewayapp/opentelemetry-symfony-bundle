<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use OpenTelemetry\API\Common\Time\Clock;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\ClientAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use OpenTelemetry\SemConv\Attributes\UserAgentAttributes;
use OpenTelemetry\SemConv\Incubating\Attributes\HttpIncubatingAttributes;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Baggage;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanCustomization;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Routing\RouteTemplateResolver;
use Traceway\OpenTelemetryBundle\Util\CapturedHeaders;
use Traceway\OpenTelemetryBundle\Util\FragmentFailure;
use Traceway\OpenTelemetryBundle\Util\HeaderBagGetter;
use Traceway\OpenTelemetryBundle\Util\HttpMethodResolver;
use Traceway\OpenTelemetryBundle\Util\ProtocolVersion;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;
use Traceway\OpenTelemetryBundle\Util\StreamFailure;
use Traceway\OpenTelemetryBundle\Util\UrlSanitizer;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/**
 * Automatic HTTP request instrumentation for Symfony using OpenTelemetry.
 *
 * Creates a SERVER span per request with proper URL path templates,
 * semantic conventions, sub-request handling, and exception recording.
 */
final class OpenTelemetrySubscriber implements EventSubscriberInterface, ResetInterface
{
    use TracerAwareTrait;

    /** @var string[] */
    private readonly array $excludedPaths;

    /** @var list<string> */
    private readonly array $capturedRequestHeaders;

    /** @var list<string> */
    private readonly array $capturedResponseHeaders;

    private readonly RouteTemplateResolver $routeTemplateResolver;
    private readonly HeaderBagGetter $headerGetter;

    /** @var \WeakMap<Request, RequestSpan> */
    private \WeakMap $requestData;

    /**
     * @param string   $tracerName               Instrumentation library name
     * @param string[] $excludedPaths            URL path prefixes to skip (must start with /)
     * @param bool     $recordClientIp           Whether to record client.address
     * @param int      $errorStatusThreshold     HTTP status codes >= this are marked as errors
     * @param int      $recordExceptionMinStatus Skip recordException() for HTTP exceptions below this status (0 = record all)
     * @param string[] $capturedRequestHeaders   Request headers to record as http.request.header.*
     * @param string[] $capturedResponseHeaders  Response headers to record as http.response.header.*
     */
    public function __construct(
        private readonly string $tracerName = 'opentelemetry-symfony',
        array $excludedPaths = [],
        private readonly bool $recordClientIp = true,
        private readonly int $errorStatusThreshold = 500,
        ?RouteTemplateResolver $routeTemplateResolver = null,
        private readonly int $recordExceptionMinStatus = 0,
        array $capturedRequestHeaders = [],
        array $capturedResponseHeaders = [],
        private readonly ?SpanCustomization $customization = null,
        private readonly ?Baggage $baggage = null,
    ) {
        $this->excludedPaths = array_values($excludedPaths);
        $this->capturedRequestHeaders = array_values($capturedRequestHeaders);
        $this->capturedResponseHeaders = array_values($capturedResponseHeaders);
        $this->requestData = new \WeakMap();
        $this->routeTemplateResolver = $routeTemplateResolver ?? new RouteTemplateResolver();
        $this->headerGetter = new HeaderBagGetter();
    }

    /**
     * @return array<string, string|array{0: string, 1: int}|list<array{0: string, 1: int}>>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => [
                ['onRequest', 256],
                ['onRoute', 30],
            ],
            KernelEvents::EXCEPTION => ['onException', 0],
            KernelEvents::RESPONSE => ['onResponse', -256],
            KernelEvents::FINISH_REQUEST => [
                ['onFinishRequestDetachScope', -256],
                ['onFinishRequestEndSpan', -256],
            ],
            KernelEvents::TERMINATE => [
                ['onTerminateStart', 1024],
                ['onTerminate', -1024],
            ],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $tracer = $this->getTracer();
        if (!$tracer->isEnabled()) {
            return;
        }

        $request = $event->getRequest();

        if ([] !== $this->excludedPaths && $this->isExcluded($request)) {
            return;
        }

        $main = $event->isMainRequest();
        $current = Context::getCurrent();
        // Without a traced main request (excluded path, rejected host) a sub-request would become a trace of its own.
        if (!$main && !Span::fromContext($current)->getContext()->isValid()) {
            return;
        }

        $method = $request->getMethod();
        $normalized = HttpMethodResolver::normalize($method);
        $spanBuilder = $tracer
            ->spanBuilder(HttpMethodResolver::OTHER === $normalized ? 'HTTP' : $normalized)
            ->setSpanKind($main ? SpanKind::KIND_SERVER : SpanKind::KIND_INTERNAL)
            ->setAttributes($this->requestAttributes($request, $method, $normalized));

        $parentContext = $current;
        if ($main) {
            $parentContext = $this->baggage?->extract($request->headers, $current)
                ?? Globals::propagator()->extract($request->headers, $this->headerGetter, $current);

            $requestTime = $request->server->get('REQUEST_TIME_FLOAT');
            if (null !== $requestTime && is_numeric($requestTime)) {
                $spanBuilder->setStartTimestamp((int) ((float) $requestTime * 1_000_000_000));
            }
        }

        $span = $spanBuilder->setParent($parentContext)->startSpan();

        if ($span->isRecording()) {
            $distributedTraceId = $request->headers->get('traceway-trace-id');
            if (null !== $distributedTraceId && '' !== $distributedTraceId) {
                $span->setAttribute('traceway.distributed_trace_id', Utf8::scrub($distributedTraceId));
            }
        }

        $context = $span->storeInContext($parentContext);
        if ($main) {
            $context = MainSpan::storeIn($context, $span);
        }

        $this->requestData[$request] = new RequestSpan(OpenSpan::activate($this, $span, $context, parent: $current), $context);
    }

    /**
     * Once the router has resolved, set http.route and rename the span to
     * "{method} {route template}" (e.g. GET /api/items/{id}). Unrouted
     * requests keep the bare method name and no http.route, per semconv.
     */
    public function onRoute(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $span = $this->requestData[$request]->open->span ?? null;
        if (null === $span || !$span->isRecording()) {
            return;
        }

        $route = $this->routeTemplateResolver->resolve($request);
        if (null === $route && null === $this->customization) {
            return;
        }

        $name = HttpMethodResolver::spanNameMethod($request->getMethod());
        if (null !== $route) {
            $name .= ' '.$route;
            $span->updateName($name);
            $span->setAttribute(HttpAttributes::HTTP_ROUTE, $route);
        }

        $this->customization?->apply($span, $request, $name);
    }

    public function onException(ExceptionEvent $event): void
    {
        $data = $this->requestData[$event->getRequest()] ?? null;
        if (null === $data || !$data->open->span->isRecording()) {
            return;
        }

        $throwable = $event->getThrowable();
        if ($throwable === $data->open->recordedFailure?->get()) {
            return;
        }
        if (self::shouldRecordException($throwable, $this->recordExceptionMinStatus)) {
            SpanFailure::recordException($data->open->span, $throwable);
        }

        // The page goes on rendering without the fragment that failed.
        if (FragmentFailure::isReportedBy($event)) {
            return;
        }

        // Keeps the error page out of the template span the exception left open.
        $data->open->closeAbandoned($throwable);

        // Error status is irreversible, so defer the decision until the final status is known:
        // semconv says 4xx on SERVER spans MUST stay unset, and listeners may map any exception to 4xx.
        $data->open->failure = $throwable;
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $data = $this->requestData[$request] ?? null;
        if (null === $data) {
            return;
        }

        $response = $event->getResponse();
        $isRecorded = $this->applyResponse($data, $request, $response);

        if (!$event->isMainRequest()) {
            return;
        }

        // Also when the request is not sampled: without its context, every span of the callback would start a trace.
        if ($response instanceof StreamedResponse) {
            $this->traceStream($data, $response);
        }
        if ($isRecorded) {
            Globals::responsePropagator()->inject($response, ResponsePropagationSetter::instance(), Context::getCurrent());
        }
    }

    /** The callback runs after the kernel detached the request scope, while the response is being sent. */
    private function traceStream(RequestSpan $data, StreamedResponse $response): void
    {
        if (null === $callback = $response->getCallback()) {
            return;
        }

        $open = $data->open;
        $context = $data->context;
        $threshold = $this->errorStatusThreshold;
        $minimum = $this->recordExceptionMinStatus;
        $response->setCallback(static function () use ($callback, $open, $context, $threshold, $minimum): void {
            $open->endTimestamp = null;
            $open->resume($context);

            try {
                $callback();
            } catch (\Throwable $e) {
                $status = StreamFailure::statusCode($e, headers_sent());
                if (null !== $status) {
                    $open->span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $status);
                }
                if (self::shouldRecordException($e, $minimum)) {
                    SpanFailure::recordException($open->span, $e);
                }
                if (null === $status || $status >= $threshold) {
                    SpanFailure::mark($open->span, $e);
                }
                // Symfony's error handler reports it once more, through kernel.exception.
                $open->recordedFailure = \WeakReference::create($e);

                throw $e;
            } finally {
                $open->detach();
                // After a failure here kernel.terminate may never come, and a worker would idle until reset() ends the span.
                $open->endTimestamp = Clock::getDefault()->now();
            }
        });
    }

    /**
     * Records the response on the request's span once. Returns false when there is no recording span.
     */
    private function applyResponse(RequestSpan $data, Request $request, Response $response): bool
    {
        $span = $data->open->span;
        if (!$span->isRecording()) {
            $data->responded = true;

            return false;
        }

        $exception = $data->open->failure;
        $data->open->failure = null;
        // An error page for what failed after the response was sent is one the client never saw.
        $isTooLate = $data->responded && null !== $data->open->endTimestamp;
        $data->responded = true;

        $statusCode = $response->getStatusCode();
        if (!$isTooLate) {
            $span->setAttribute(HttpAttributes::HTTP_RESPONSE_STATUS_CODE, $statusCode);

            $requestBodySize = $request->headers->get('Content-Length');
            if (null !== $requestBodySize && ctype_digit($requestBodySize)) {
                $span->setAttribute(HttpIncubatingAttributes::HTTP_REQUEST_BODY_SIZE, (int) $requestBodySize);
            }

            $responseBodySize = $response->headers->get('Content-Length');
            if (null !== $responseBodySize && ctype_digit($responseBodySize)) {
                $span->setAttribute(HttpIncubatingAttributes::HTTP_RESPONSE_BODY_SIZE, (int) $responseBodySize);
            }

            if ([] !== $this->capturedResponseHeaders) {
                $headers = $response->headers->all();
                $span->setAttributes(CapturedHeaders::attributes(CapturedHeaders::RESPONSE, $this->capturedResponseHeaders, static fn (string $name): array => CapturedHeaders::fromArray($headers, $name)));
            }
        }

        // The error page is rendered by a sub-request of its own, which succeeded when it returns a 500.
        if ($statusCode >= $this->errorStatusThreshold && !$request->attributes->get('exception') instanceof \Throwable) {
            if ($exception instanceof \Throwable) {
                SpanFailure::mark($span, $exception);
            } else {
                $span->setAttribute(ErrorAttributes::ERROR_TYPE, (string) $statusCode);
                $span->setStatus(StatusCode::STATUS_ERROR);
            }
        }

        return true;
    }

    public function onFinishRequestDetachScope(FinishRequestEvent $event): void
    {
        $open = $this->requestData[$event->getRequest()]->open ?? null;
        if (null === $open) {
            return;
        }

        $open->detach();
        // Used when kernel.terminate never comes, as for the main requests HttpCache makes for ESI fragments.
        $open->endTimestamp = Clock::getDefault()->now();
    }

    /**
     * End sub-request spans immediately. Main request spans are ended on TERMINATE.
     */
    public function onFinishRequestEndSpan(FinishRequestEvent $event): void
    {
        $request = $event->getRequest();
        $data = $this->requestData[$request] ?? null;
        if (null === $data) {
            return;
        }

        $span = $data->open->span;
        $exception = $data->open->failure;
        if ($exception instanceof \Throwable) {
            // No response was produced, so the request genuinely ended with this error.
            SpanFailure::mark($span, $exception);
        } elseif ($event->isMainRequest()) {
            return;
        } elseif (!$data->responded) {
            // The exception goes to whoever made the sub-request without passing through kernel.exception.
            $span->setAttribute(ErrorAttributes::ERROR_TYPE, ErrorAttributes::ERROR_TYPE_VALUE_OTHER);
            $span->setStatus(StatusCode::STATUS_ERROR, 'The sub-request did not produce a response');
        }

        $data->open->end();
        unset($this->requestData[$request]);
    }

    /** The response is sent by now; what terminate listeners do next is not part of the request. */
    public function onTerminateStart(TerminateEvent $event): void
    {
        $open = $this->requestData[$event->getRequest()]->open ?? null;
        if (null !== $open) {
            $open->endTimestamp = Clock::getDefault()->now();
        }
    }

    /**
     * End the main request span after the response has been sent to the client
     * and clean up references to allow garbage collection.
     */
    public function onTerminate(TerminateEvent $event): void
    {
        $request = $event->getRequest();

        // The sent response stands in when kernel.response was skipped, as Symfony 8.1.0 did on exceptions.
        $data = $this->requestData[$request] ?? null;
        if (null === $data) {
            return;
        }
        if (!$data->responded) {
            $this->applyResponse($data, $request, $event->getResponse());
        }

        $data->open->end($data->open->endTimestamp);

        unset($this->requestData[$request]);
    }

    public function __destruct()
    {
        OpenSpan::drain($this);
    }

    public function reset(): void
    {
        $this->resetTracer();
        // Ends aborted requests so their scopes can't parent the next request.
        OpenSpan::drain($this);
        if (0 !== \count($this->requestData)) {
            $this->requestData = new \WeakMap();
        }
    }

    // Only filters the exception event; span status and error.type are decided later from the response.
    private static function shouldRecordException(\Throwable $throwable, int $minimum): bool
    {
        return 0 === $minimum
            || !$throwable instanceof HttpExceptionInterface
            || $throwable->getStatusCode() >= $minimum;
    }

    private function isExcluded(Request $request): bool
    {
        $path = $request->getPathInfo();

        foreach ($this->excludedPaths as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string|int|list<string>|null>
     */
    private function requestAttributes(Request $request, string $method, string $normalizedMethod): array
    {
        $userAgent = $request->headers->get('User-Agent');

        $attributes = [
            HttpAttributes::HTTP_REQUEST_METHOD => $normalizedMethod,
            UrlAttributes::URL_PATH => Utf8::scrub($request->getBaseUrl().$request->getPathInfo()),
            UrlAttributes::URL_SCHEME => $request->getScheme(),
            ServerAttributes::SERVER_ADDRESS => $request->getHost(),
            ServerAttributes::SERVER_PORT => $request->getPort(),
            UserAgentAttributes::USER_AGENT_ORIGINAL => null === $userAgent ? null : Utf8::scrub($userAgent),
            NetworkAttributes::NETWORK_PROTOCOL_VERSION => ProtocolVersion::fromServerProtocol($request->getProtocolVersion()),
        ];

        if ($normalizedMethod !== $method) {
            $attributes[HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL] = $method;
        }

        // The direct TCP peer, distinct from the proxy-resolved client.address.
        if ($this->recordClientIp && \is_string($peerAddress = $request->server->get('REMOTE_ADDR')) && '' !== $peerAddress) {
            $attributes[NetworkAttributes::NETWORK_PEER_ADDRESS] = $peerAddress;

            $peerPort = $request->server->get('REMOTE_PORT');
            if (is_numeric($peerPort)) {
                $attributes[NetworkAttributes::NETWORK_PEER_PORT] = (int) $peerPort;
            }
        }

        $queryString = $request->getQueryString();
        if (null !== $queryString) {
            $attributes[UrlAttributes::URL_QUERY] = UrlSanitizer::sanitizeQuery($queryString);
        }

        if ($this->recordClientIp) {
            $clientIp = $request->getClientIp();
            if (null !== $clientIp) {
                $attributes[ClientAttributes::CLIENT_ADDRESS] = $clientIp;
            }
        }

        if ([] !== $this->capturedRequestHeaders) {
            $headers = $request->headers->all();
            $attributes += CapturedHeaders::attributes(CapturedHeaders::REQUEST, $this->capturedRequestHeaders, static fn (string $name): array => CapturedHeaders::fromArray($headers, $name));
        }

        return $attributes;
    }
}
