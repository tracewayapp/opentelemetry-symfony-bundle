<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\HttpClient\Guzzle;

use GuzzleHttp\Promise\CancellationException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\TransferStats;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Baggage;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\RequestMeter;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\RequestTracer;

/**
 * Guzzle handler-stack middleware: one CLIENT span and one http.client.* metric
 * measurement per attempt, with http.request.resend_count from Guzzle's
 * redirect and retry middlewares.
 *
 * Push it onto the stack (not unshift) so it sits below those middlewares and
 * sees every redirected or retried request:
 *
 *     $stack = HandlerStack::create();
 *     $stack->push($middleware, 'otel');
 *     $stack->unshift(OpenTelemetryMiddleware::parentContext(), 'otel_parent');
 */
final class OpenTelemetryMiddleware implements ResetInterface
{
    public const NAME = 'otel';
    public const PARENT_NAME = 'otel_parent';

    private const PARENT_OPTION = 'traceway_parent_context';

    private readonly RequestTracer $tracer;

    /**
     * @param string[] $excludedHosts
     * @param string[] $capturedRequestHeaders
     * @param string[] $capturedResponseHeaders
     * @param string[] $propagateTo
     */
    public function __construct(
        string $tracerName = 'opentelemetry-symfony',
        array $excludedHosts = [],
        ?RequestTracer $tracer = null,
        private readonly ?RequestMeter $meter = null,
        array $capturedRequestHeaders = [],
        array $capturedResponseHeaders = [],
        array $propagateTo = [],
        ?Baggage $baggage = null,
    ) {
        $this->tracer = $tracer ?? new RequestTracer($tracerName, $excludedHosts, $capturedRequestHeaders, $capturedResponseHeaders, $propagateTo, $baggage);
    }

    /**
     * @param callable(RequestInterface, array<mixed>): PromiseInterface $handler
     *
     * @return callable(RequestInterface, array<mixed>): PromiseInterface
     */
    public function __invoke(callable $handler): callable
    {
        $traced = function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            if (FiberContext::isUnbound()) {
                return $handler($request, $options);
            }
            $traced = $this->tracer->shouldTrace($request);
            $metered = null !== $this->meter && $this->meter->shouldMeter($request);
            if (!$traced && !$metered) {
                return $handler($request, $options);
            }

            $span = null;
            if ($traced) {
                $parent = ($options[self::PARENT_OPTION] ?? null) instanceof ContextInterface ? $options[self::PARENT_OPTION] : null;
                [$span, $request] = $this->tracer->start($request, self::resendCount($options), $parent);
            }
            $measurement = $metered ? $this->meter->start($request) : null;

            if (null !== $span) {
                $options['on_stats'] = $this->recordPeerOnStats($span, $options['on_stats'] ?? null);
            }

            try {
                $promise = $handler($request, $options);
            } catch (\Throwable $e) {
                $this->fail($span, $measurement, $e);

                throw $e;
            }

            // Cancelling the promise returned below skips its callbacks, so this one watches the transport's own.
            $promise->then(null, function (mixed $reason) use ($span, $measurement): void {
                if ($reason instanceof CancellationException) {
                    $span?->end();
                    null !== $measurement && $this->meter?->recordCancellation($measurement);
                }
            });

            return $promise->then(
                function (mixed $response) use ($span, $measurement): mixed {
                    if ($response instanceof ResponseInterface) {
                        null !== $span && $this->tracer->recordResponse($span, $response);
                        null !== $measurement && $this->meter?->recordResponse($measurement, $response);
                    }
                    $span?->end();

                    return $response;
                },
                function (mixed $reason) use ($span, $measurement): PromiseInterface {
                    if ($reason instanceof CancellationException) {
                        return Create::rejectionFor($reason);
                    }

                    $this->fail($span, $measurement, $reason instanceof \Throwable ? $reason : new \RuntimeException(\is_scalar($reason) ? (string) $reason : 'Request rejected'));

                    return Create::rejectionFor($reason);
                },
            );
        };

        return $traced;
    }

    /** Unshifted outermost, so redirects and retries reuse the first attempt's context as their parent. */
    public static function parentContext(): \Closure
    {
        return self::pinParentContext(...);
    }

    public function reset(): void
    {
        $this->tracer->reset();
        $this->meter?->reset();
    }

    /**
     * @param array{start: int|float, attributes: array<non-empty-string, string|int>, requestBodySize: ?int}|null $measurement
     */
    private function fail(?SpanInterface $span, ?array $measurement, \Throwable $e): void
    {
        if (null !== $span) {
            $this->tracer->recordFailure($span, $e);
            $span->end();
        }
        if (null !== $measurement) {
            $this->meter?->recordFailure($measurement, $e);
        }
    }

    /**
     * The curl handler reports the connected peer through on_stats before it
     * settles the promise, on failures too. The application's own on_stats
     * callback, if any, still runs, unchanged.
     */
    private function recordPeerOnStats(SpanInterface $span, mixed $applicationCallback): \Closure
    {
        return function (TransferStats $stats) use ($span, $applicationCallback): void {
            try {
                $this->tracer->recordPeer($span, $stats->getHandlerStat('primary_ip'), $stats->getHandlerStat('primary_port'));
            } catch (\Throwable) {
            }

            if (\is_callable($applicationCallback)) {
                $applicationCallback($stats);
            }
        };
    }

    /** @param callable(RequestInterface, array<mixed>): PromiseInterface $handler */
    private static function pinParentContext(callable $handler): \Closure
    {
        return static function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            if (!FiberContext::isUnbound() && !($options[self::PARENT_OPTION] ?? null) instanceof ContextInterface) {
                $options[self::PARENT_OPTION] = Context::getCurrent();
            }

            return $handler($request, $options);
        };
    }

    /**
     * Redirects and retries re-enter the stack with Guzzle's own counters in the options.
     *
     * @param array<mixed> $options
     */
    private static function resendCount(array $options): int
    {
        $redirects = $options['__redirect_count'] ?? 0;
        $retries = $options['retries'] ?? 0;

        return (\is_int($redirects) ? $redirects : 0) + (\is_int($retries) ? $retries : 0);
    }
}
