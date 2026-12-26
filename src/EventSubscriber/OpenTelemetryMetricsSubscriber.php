<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use OpenTelemetry\API\Metrics\UpDownCounterInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\NetworkAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\MeterAwareTrait;
use Traceway\OpenTelemetryBundle\Instrumentation\WhenFreed;
use Traceway\OpenTelemetryBundle\Metrics\DurationBoundaries;
use Traceway\OpenTelemetryBundle\Routing\RouteTemplateResolver;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;
use Traceway\OpenTelemetryBundle\Util\HttpMethodResolver;
use Traceway\OpenTelemetryBundle\Util\ProtocolVersion;
use Traceway\OpenTelemetryBundle\Util\StreamFailure;

/**
 * Emits OpenTelemetry metrics for Symfony HTTP server requests.
 *
 * Sibling of {@see OpenTelemetrySubscriber}. Only main requests are measured
 * (sub-requests are already included in the main request duration). Each
 * subscriber owns its lazy {@see MeterInterface}, caches instruments, and
 * implements {@see ResetInterface} so long-running processes (PHP-FPM
 * request recycling, Swoole, etc.) do not leak state.
 *
 * Metrics (OTel HTTP server metrics semconv):
 *   - http.server.request.duration       (Histogram, s)        [Stable]
 *   - http.server.active_requests        (UpDownCounter, {request}) [Development]
 *   - http.server.request.body.size      (Histogram, By)       [Development]
 *   - http.server.response.body.size     (Histogram, By)       [Development]
 *
 * Attributes:
 *   - http.request.method            (required) [Stable]
 *   - url.scheme                     (required) [Stable]
 *   - http.route                     (conditional, if matched) [Stable]
 *   - http.response.status_code      (conditional, on response) [Stable]
 *   - error.type                     (conditional, on failure) [Stable]
 *
 * server.address/server.port are deliberately omitted: semconv marks them
 * Opt-In on HTTP server metrics because the Host header is client-controlled
 * and would allow unbounded time-series cardinality.
 */
final class OpenTelemetryMetricsSubscriber implements EventSubscriberInterface, ResetInterface
{
    use MeterAwareTrait;
    /** @var list<string> */
    private readonly array $excludedPaths;
    private ?HistogramInterface $duration = null;
    private ?UpDownCounterInterface $activeRequests = null;
    private ?HistogramInterface $requestBodySize = null;
    private ?HistogramInterface $responseBodySize = null;

    /** @var \WeakMap<Request, array{int, WhenFreed}> */
    private \WeakMap $tokens;

    /**
     * Held strongly, so requests a worker freed before kernel.terminate can still be finished.
     *
     * @var array<int, array{start: int|float, active: array<non-empty-string, string|int>, route?: string, exception?: \Throwable, response?: array{attributes: array<non-empty-string, string|int>, requestSize: ?int, responseSize: ?int, at: int|float, context: ContextInterface}}>
     */
    private array $measurements = [];
    private int $nextToken = 0;

    /** @var \WeakMap<self, true>|null */
    private static ?\WeakMap $instances = null;

    private readonly RouteTemplateResolver $routeTemplateResolver;

    /**
     * @param string[] $excludedPaths URL path prefixes to skip (must start with /)
     */
    public function __construct(
        private readonly string $meterName = 'opentelemetry-symfony',
        array $excludedPaths = [],
        ?RouteTemplateResolver $routeTemplateResolver = null,
        private readonly int $errorStatusThreshold = 500,
    ) {
        $this->excludedPaths = array_values($excludedPaths);
        $this->tokens = new \WeakMap();
        $this->routeTemplateResolver = $routeTemplateResolver ?? new RouteTemplateResolver();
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
            KernelEvents::FINISH_REQUEST => ['onFinishRequest', -512],
            // First in line, like the end of the request span: the response is sent, and terminate work is not part of the request.
            KernelEvents::TERMINATE => ['onTerminate', 1024],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if ($this->isExcluded($request)) {
            return;
        }

        $token = $this->nextToken++;
        $this->tokens[$request] = [$token, new WhenFreed(self::finisher(\WeakReference::create($this), $token))];
        $this->measurements[$token] = ['start' => $this->startOf($request), 'active' => $this->baseAttributes($request)];
        self::finishAtShutdown($this);

        $this->countActive(1, $this->measurements[$token]['active']);
    }

    /** The request span starts at REQUEST_TIME_FLOAT, and semconv wants both to report the same duration. */
    private function startOf(Request $request): int|float
    {
        $now = hrtime(true);
        $requestTime = $request->server->get('REQUEST_TIME_FLOAT');

        return is_numeric($requestTime) ? $now - max(0.0, microtime(true) - (float) $requestTime) * 1_000_000_000 : $now;
    }

    /**
     * Once the router has resolved, capture the route path template so the
     * emitted metrics group endpoints correctly (e.g. /api/items/{id}).
     * Unrouted requests get no http.route, per semconv.
     */
    public function onRoute(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $token = $this->tokens[$event->getRequest()][0] ?? null;
        if (null === $token) {
            return;
        }

        $route = $this->routeTemplateResolver->resolve($event->getRequest());
        if (null !== $route && isset($this->measurements[$token])) {
            $this->measurements[$token]['route'] = $route;
        }
    }

    public function onException(ExceptionEvent $event): void
    {
        $token = $event->isMainRequest() ? $this->tokens[$event->getRequest()][0] ?? null : null;
        // The kernel also reports what a kernel.terminate listener throws, when the request is measured already.
        if (null !== $token && isset($this->measurements[$token])) {
            $this->measurements[$token]['exception'] = $event->getThrowable();
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $token = $event->isMainRequest() ? $this->tokens[$event->getRequest()][0] ?? null : null;
        if (null !== $token) {
            $response = $event->getResponse();
            $this->keepResponse($token, $event->getRequest(), $response);
            if ($response instanceof StreamedResponse && null !== ($callback = $response->getCallback())) {
                $subscriber = \WeakReference::create($this);
                $response->setCallback(static function () use ($subscriber, $token, $callback): void {
                    try {
                        $callback();
                    } catch (\Throwable $e) {
                        $subscriber->get()?->streamFailed($token, $e, headers_sent());

                        throw $e;
                    }
                });
            }
        }
    }

    private function streamFailed(int $token, \Throwable $error, bool $headersSent): void
    {
        if (!isset($this->measurements[$token]['response'])) {
            return;
        }

        $response = &$this->measurements[$token]['response'];
        $response['at'] = hrtime(true);
        $response['responseSize'] = null;
        $status = StreamFailure::statusCode($error, $headersSent);
        if (null !== $status) {
            $response['attributes'][HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $status;
        }
        if (null === $status || $status >= $this->errorStatusThreshold) {
            $response['attributes'][ErrorAttributes::ERROR_TYPE] = ErrorTypeResolver::resolve($error);
        } else {
            unset($response['attributes'][ErrorAttributes::ERROR_TYPE]);
        }
    }

    /** Unhandled exceptions never reach onResponse nor kernel.terminate; the failed request must still be measured. */
    public function onFinishRequest(FinishRequestEvent $event): void
    {
        $token = $event->isMainRequest() ? $this->tokens[$event->getRequest()][0] ?? null : null;
        if (null === $token || isset($this->measurements[$token]['response']) || !isset($this->measurements[$token]['exception'])) {
            return;
        }

        $this->finish($token, hrtime(true), $event->getRequest());
    }

    /** The sent response stands in when kernel.response was skipped, as Symfony 8.1.0 did on exceptions. */
    public function onTerminate(TerminateEvent $event): void
    {
        $token = $this->tokens[$event->getRequest()][0] ?? null;
        if (null === $token) {
            return;
        }

        if (!isset($this->measurements[$token]['response'])) {
            $this->keepResponse($token, $event->getRequest(), $event->getResponse());
        }

        $this->finish($token, hrtime(true));
    }

    public function __destruct()
    {
        $this->finishAll();
    }

    public function reset(): void
    {
        $this->finishAll();
        $this->resetMeter();
        $this->duration = null;
        $this->activeRequests = null;
        $this->requestBodySize = null;
        $this->responseBodySize = null;
        $this->tokens = new \WeakMap();
    }

    private function keepResponse(int $token, Request $request, Response $response): void
    {
        $measurement = $this->measurements[$token] ?? null;
        if (null === $measurement) {
            return;
        }

        $attributes = $this->requestMetricAttributes($request, $measurement);
        $statusCode = $response->getStatusCode();
        $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $statusCode;

        // Semconv: error.type only when the request actually ended with an error (handled 4xx doesn't).
        if ($statusCode >= $this->errorStatusThreshold) {
            $attributes[ErrorAttributes::ERROR_TYPE] = isset($measurement['exception'])
                ? ErrorTypeResolver::resolve($measurement['exception'])
                : (string) $statusCode;
        }

        $this->measurements[$token]['response'] = [
            'attributes' => $attributes,
            'requestSize' => self::contentLength($request->headers->get('Content-Length')),
            'responseSize' => self::contentLength($response->headers->get('Content-Length')),
            'at' => hrtime(true),
            // Recorded after the request scope is gone, so exemplars need the context they belong to.
            'context' => Context::getCurrent(),
        ];
    }

    private function finish(int $token, int|float $end, ?Request $failedRequest = null): void
    {
        $measurement = $this->measurements[$token] ?? null;
        unset($this->measurements[$token]);
        if (null === $measurement) {
            return;
        }

        $this->countActive(-1, $measurement['active']);
        $durationSeconds = ($end - $measurement['start']) / 1_000_000_000;

        try {
            if (isset($measurement['response'])) {
                ['attributes' => $attributes, 'requestSize' => $requestSize, 'responseSize' => $responseSize, 'context' => $context] = $measurement['response'];
                $this->getDurationHistogram()->record($durationSeconds, $attributes, $context);
                if (null !== $requestSize) {
                    $this->getRequestBodySizeHistogram()->record($requestSize, $attributes, $context);
                }
                if (null !== $responseSize) {
                    $this->getResponseBodySizeHistogram()->record($responseSize, $attributes, $context);
                }
            } elseif (isset($measurement['exception']) && null !== $failedRequest) {
                $attributes = $this->requestMetricAttributes($failedRequest, $measurement);
                $attributes[ErrorAttributes::ERROR_TYPE] = ErrorTypeResolver::resolve($measurement['exception']);
                $this->getDurationHistogram()->record($durationSeconds, $attributes);
            }
        } catch (\Throwable) {
        }
    }

    /** Requests that got a response but no kernel.terminate: a client that left mid-stream, HttpCache's ESI requests. */
    private function finishAll(): void
    {
        foreach (array_keys($this->measurements) as $token) {
            $this->finishUnterminated($token);
        }
    }

    private function finishUnterminated(int $token): void
    {
        $this->finish($token, $this->measurements[$token]['response']['at'] ?? hrtime(true));
    }

    /**
     * @param \WeakReference<self> $subscriber which must not be kept alive by the requests it measures
     *
     * @return \Closure(): void
     */
    private static function finisher(\WeakReference $subscriber, int $token): \Closure
    {
        return static function () use ($subscriber, $token): void {
            $subscriber->get()?->finishUnterminated($token);
        };
    }

    // The SDK moves its own shutdown to the end of the queue, so these measurements still reach the exporter.
    private static function finishAtShutdown(self $instance): void
    {
        if (null === self::$instances) {
            self::$instances = new \WeakMap();
            register_shutdown_function(static function (): void {
                foreach (self::$instances ?? [] as $instance => $_) {
                    $instance->finishAll();
                }
            });
        }
        self::$instances[$instance] = true;
    }

    /** @param array<non-empty-string, string|int> $attributes */
    private function countActive(int $change, array $attributes): void
    {
        try {
            $this->getActiveRequestsCounter()->add($change, $attributes);
        } catch (\Throwable) {
        }
    }

    private static function contentLength(?string $header): ?int
    {
        return null !== $header && ctype_digit($header) ? (int) $header : null;
    }

    /**
     * @return array<non-empty-string, string|int>
     */
    private function baseAttributes(Request $request): array
    {
        return [
            HttpAttributes::HTTP_REQUEST_METHOD => HttpMethodResolver::normalize($request->getMethod()),
            UrlAttributes::URL_SCHEME => $request->getScheme(),
        ];
    }

    /**
     * Duration/body-size attribute set; active_requests deliberately stays on baseAttributes() per spec.
     *
     * @param array{route?: string} $data
     *
     * @return array<non-empty-string, string|int>
     */
    private function requestMetricAttributes(Request $request, array $data): array
    {
        $attributes = $this->baseAttributes($request);

        if (isset($data['route'])) {
            $attributes[HttpAttributes::HTTP_ROUTE] = $data['route'];
        }

        $version = ProtocolVersion::fromServerProtocol($request->getProtocolVersion());
        if (null !== $version) {
            $attributes[NetworkAttributes::NETWORK_PROTOCOL_VERSION] = $version;
        }

        return $attributes;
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

    private function getDurationHistogram(): HistogramInterface
    {
        return $this->duration ??= $this->getMeter()->createHistogram(
            $this->metricName('duration'),
            's',
            'Duration of HTTP server requests',
            ['ExplicitBucketBoundaries' => DurationBoundaries::SECONDS],
        );
    }

    private function getActiveRequestsCounter(): UpDownCounterInterface
    {
        return $this->activeRequests ??= $this->getMeter()->createUpDownCounter(
            $this->metricName('active_requests'),
            '{request}',
            'Number of active HTTP server requests',
        );
    }

    private function getRequestBodySizeHistogram(): HistogramInterface
    {
        return $this->requestBodySize ??= $this->getMeter()->createHistogram(
            $this->metricName('request_body_size'),
            'By',
            'Size of HTTP server request bodies',
        );
    }

    private function getResponseBodySizeHistogram(): HistogramInterface
    {
        return $this->responseBodySize ??= $this->getMeter()->createHistogram(
            $this->metricName('response_body_size'),
            'By',
            'Size of HTTP server response bodies',
        );
    }

    /**
     * Central metric name resolution. Ready for OTEL_SEMCONV_STABILITY_OPT_IN
     * dual-emit if the spec introduces alternative names.
     *
     * @param 'duration'|'active_requests'|'request_body_size'|'response_body_size' $key
     */
    private function metricName(string $key): string
    {
        return match ($key) {
            'duration' => 'http.server.request.duration',
            'active_requests' => 'http.server.active_requests',
            'request_body_size' => 'http.server.request.body.size',
            'response_body_size' => 'http.server.response.body.size',
        };
    }
}
