<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\HttpClient;

use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\RequestMeter;
use Traceway\OpenTelemetryBundle\Instrumentation\MeterAwareTrait;
use Traceway\OpenTelemetryBundle\Metrics\DurationBoundaries;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;
use Traceway\OpenTelemetryBundle\Util\HttpMethodResolver;
use Traceway\OpenTelemetryBundle\Util\UrlParts;

/**
 * Decorates any Symfony HttpClient to emit OpenTelemetry metrics for
 * outgoing requests, sibling of {@see TraceableHttpClient} on the trace side.
 *
 * Includes the same re-entrance guard as the trace decorator: if an outgoing
 * HTTP call is triggered while already inside a measured call (e.g. the OTLP
 * exporter sending metrics via this client), the nested call passes through
 * without recording.
 *
 * Metrics (OTel HTTP client metrics semconv):
 *   - http.client.request.duration       (Histogram, s)  [Stable]
 *   - http.client.request.body.size      (Histogram, By) [Development]
 *   - http.client.response.body.size     (Histogram, By) [Development]
 *
 * Attributes:
 *   - http.request.method        (required) [Stable]
 *   - server.address             (required) [Stable]
 *   - server.port                (required) [Stable]
 *   - url.scheme                 [Stable]
 *   - http.response.status_code  (on response) [Stable]
 *   - error.type                 (on failure) [Stable]
 */
final class MeteredHttpClient implements HttpClientInterface, ResetInterface
{
    use HostExclusionTrait;

    use MeterAwareTrait;
    private ?HistogramInterface $duration = null;
    private ?HistogramInterface $requestBodySize = null;
    private ?HistogramInterface $responseBodySize = null;

    /** Prevents recursive instrumentation when the exporter uses this client. */
    private bool $inFlight = false;

    /** Captured from withOptions() so relative URLs keep Required attributes on sync failures. */
    private ?string $baseUri = null;

    /**
     * @param string[] $excludedHosts Hostnames to skip metrics for (e.g. OTLP collector)
     */
    public function __construct(
        private HttpClientInterface $client,
        private readonly string $meterName = 'opentelemetry-symfony',
        array $excludedHosts = [],
    ) {
        $this->excludedHosts = array_map('strtolower', array_values($excludedHosts));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (FiberContext::isUnbound() || $this->inFlight || $this->isExcluded(UrlParts::absolute($url, $options['base_uri'] ?? $this->baseUri)) || true === Context::getCurrent()->get(RequestMeter::inFlightKey())) {
            return $this->client->request($method, $url, $options);
        }

        $attributeUrl = $url;
        $baseUri = isset($options['base_uri']) && \is_string($options['base_uri']) ? $options['base_uri'] : $this->baseUri;
        $parsed = parse_url($url);
        if (null !== $baseUri && (!\is_array($parsed) || !isset($parsed['host'], $parsed['scheme']))) {
            $attributeUrl = UrlParts::join($baseUri, $url);
        }

        $attributes = $this->requestAttributes($method, $attributeUrl);
        $bodySize = $this->extractRequestBodySize($options);

        $start = hrtime(true);
        $this->inFlight = true;

        try {
            $response = $this->client->request($method, $url, $options);
        } catch (\Throwable $e) {
            $this->recordFailure($start, $attributes, $e, $bodySize);

            throw $e;
        } finally {
            $this->inFlight = false;
        }

        return new MeteredResponse($response, $this, $start, $attributes, $bodySize);
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        if ($responses instanceof ResponseInterface) {
            $responses = [$responses];
        }

        $meteredMap = new \SplObjectStorage();
        $underlyingResponses = [];

        foreach ($responses as $response) {
            if ($response instanceof MeteredResponse) {
                $inner = $response->getInnerResponse();
                $meteredMap[$inner] = $response;
                $underlyingResponses[] = $inner;
            } else {
                $meteredMap[$response] = $response;
                $underlyingResponses[] = $response;
            }
        }

        return new ResponseStream((function () use ($meteredMap, $underlyingResponses, $timeout) {
            foreach ($this->client->stream($underlyingResponses, $timeout) as $response => $chunk) {
                $metered = $meteredMap[$response];
                if ($metered instanceof MeteredResponse) {
                    try {
                        if (StreamedChunk::isLast($chunk)) {
                            $metered->finalizeFromStream();
                        }
                    } catch (\Throwable $e) {
                        $metered->finalizeStreamError($e);
                    }
                }
                yield $metered => $chunk;
            }
        })());
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);

        if (\array_key_exists('base_uri', $options)) {
            $clone->baseUri = \is_string($options['base_uri']) ? $options['base_uri'] : null;
        }

        return $clone;
    }

    public function reset(): void
    {
        $this->resetMeter();
        $this->duration = null;
        $this->requestBodySize = null;
        $this->responseBodySize = null;
        $this->resetHostExclusion();
        $this->inFlight = false;

        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }

    /**
     * @internal called by {@see MeteredResponse} when the response finalizes successfully
     *
     * @param array<non-empty-string, string|int> $attributes
     */
    public function recordResponse(int|float $start, array $attributes, int $statusCode, ?int $responseBodySize, ?int $requestBodySize = null): void
    {
        try {
            $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] = $statusCode;

            if ($statusCode >= 400) {
                $attributes[ErrorAttributes::ERROR_TYPE] = (string) $statusCode;
            }
            // The SDK keys streams by attribute order; sorted keys match RequestMeter's series.
            ksort($attributes);

            $this->recordDuration($start, $attributes, $requestBodySize);

            if (null !== $responseBodySize) {
                $this->getResponseBodySizeHistogram()->record($responseBodySize, $attributes);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * @internal called by {@see MeteredResponse} or by {@see self::request} when a request/response fails
     *
     * @param array<non-empty-string, string|int> $attributes
     */
    public function recordFailure(int|float $start, array $attributes, \Throwable $exception, ?int $requestBodySize = null): void
    {
        try {
            $attributes[ErrorAttributes::ERROR_TYPE] = ErrorTypeResolver::resolve($exception);
            ksort($attributes);

            $this->recordDuration($start, $attributes, $requestBodySize);
        } catch (\Throwable) {
        }
    }

    /**
     * @internal called by {@see MeteredResponse} when the caller cancels the response
     *
     * @param array<non-empty-string, string|int> $attributes
     */
    public function recordCancellation(int|float $start, array $attributes, ?int $requestBodySize = null): void
    {
        try {
            // Semconv: a cancellation is no error, but a 4xx or 5xx received before it is.
            $received = $attributes[HttpAttributes::HTTP_RESPONSE_STATUS_CODE] ?? 0;
            if ($received >= 400) {
                $attributes[ErrorAttributes::ERROR_TYPE] = (string) $received;
            }
            ksort($attributes);

            $this->recordDuration($start, $attributes, $requestBodySize);
        } catch (\Throwable) {
        }
    }

    /**
     * @param array<non-empty-string, string|int> $attributes
     */
    private function recordDuration(int|float $start, array $attributes, ?int $requestBodySize): void
    {
        $durationSeconds = (hrtime(true) - $start) / 1_000_000_000;
        $this->getDurationHistogram()->record($durationSeconds, $attributes);

        // Recorded here, not pre-flight, so the attribute set matches the duration histogram.
        if (null !== $requestBodySize) {
            $this->getRequestBodySizeHistogram()->record($requestBodySize, $attributes);
        }
    }

    /**
     * @return array<non-empty-string, string|int>
     */
    private function requestAttributes(string $method, string $url): array
    {
        $parsed = parse_url($url);

        $attributes = [
            HttpAttributes::HTTP_REQUEST_METHOD => HttpMethodResolver::normalize($method),
        ];

        if (\is_array($parsed)) {
            if (null !== ($host = UrlParts::host($parsed))) {
                $attributes[ServerAttributes::SERVER_ADDRESS] = $host;

                $port = UrlParts::port($parsed);
                if (null !== $port) {
                    $attributes[ServerAttributes::SERVER_PORT] = $port;
                }
            }
            if (isset($parsed['scheme'])) {
                $attributes[UrlAttributes::URL_SCHEME] = $parsed['scheme'];
            }
        }

        return $attributes;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function extractRequestBodySize(array $options): ?int
    {
        if (isset($options['headers']) && \is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (!\is_string($name) || 'content-length' !== strtolower($name)) {
                    continue;
                }
                $size = \is_array($value) ? ($value[0] ?? null) : $value;
                if (is_numeric($size)) {
                    return (int) $size;
                }
            }
        }

        if (isset($options['body']) && \is_string($options['body'])) {
            return \strlen($options['body']);
        }

        return null;
    }

    private function getDurationHistogram(): HistogramInterface
    {
        return $this->duration ??= $this->getMeter()->createHistogram(
            $this->metricName('duration'),
            's',
            'Duration of outbound HTTP client requests',
            ['ExplicitBucketBoundaries' => DurationBoundaries::SECONDS],
        );
    }

    private function getRequestBodySizeHistogram(): HistogramInterface
    {
        return $this->requestBodySize ??= $this->getMeter()->createHistogram(
            $this->metricName('request_body_size'),
            'By',
            'Size of HTTP client request bodies',
        );
    }

    private function getResponseBodySizeHistogram(): HistogramInterface
    {
        return $this->responseBodySize ??= $this->getMeter()->createHistogram(
            $this->metricName('response_body_size'),
            'By',
            'Size of HTTP client response bodies',
        );
    }

    /**
     * Central metric name resolution. Ready for OTEL_SEMCONV_STABILITY_OPT_IN
     * dual-emit once further spec revisions introduce alternative names.
     *
     * @param 'duration'|'request_body_size'|'response_body_size' $key
     */
    private function metricName(string $key): string
    {
        return match ($key) {
            'duration' => 'http.client.request.duration',
            'request_body_size' => 'http.client.request.body.size',
            'response_body_size' => 'http.client.response.body.size',
        };
    }
}
