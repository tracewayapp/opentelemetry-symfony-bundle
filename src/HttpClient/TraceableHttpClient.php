<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\HttpClient;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\HttpAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use OpenTelemetry\SemConv\Attributes\UrlAttributes;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Baggage;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\RequestTracer;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\CapturedHeaders;
use Traceway\OpenTelemetryBundle\Util\HttpMethodResolver;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;
use Traceway\OpenTelemetryBundle\Util\UrlParts;
use Traceway\OpenTelemetryBundle\Util\UrlSanitizer;

/**
 * Decorates any Symfony HttpClient to create CLIENT spans for outgoing requests
 * and propagate W3C Trace Context into outgoing headers.
 *
 * Includes a re-entrance guard to prevent instrumentation loops: if an outgoing
 * HTTP call is triggered while we're already inside a traced call (e.g. the OTLP
 * exporter sending spans via this client), the nested call is passed through
 * without creating an additional span.
 */
final class TraceableHttpClient implements HttpClientInterface, ResetInterface
{
    use HostExclusionTrait;
    use TracerAwareTrait;

    /** Prevents recursive instrumentation when the exporter uses this client. */
    private bool $inFlight = false;

    /** Captured from withOptions() so relative URLs keep Required attributes on sync failures. */
    private ?string $baseUri = null;

    /**
     * @param string[] $excludedHosts           Hostnames to skip tracing for (e.g. OTLP collector)
     * @param string[] $capturedRequestHeaders  Request headers to record as http.request.header.*
     * @param string[] $capturedResponseHeaders Response headers to record as http.response.header.*
     * @param string[] $propagateTo             Hosts that receive the trace context; none means every host
     */
    public function __construct(
        private HttpClientInterface $client,
        private readonly string $tracerName = 'opentelemetry-symfony',
        array $excludedHosts = [],
        private readonly array $capturedRequestHeaders = [],
        private readonly array $capturedResponseHeaders = [],
        private readonly array $propagateTo = [],
        private readonly ?Baggage $baggage = null,
    ) {
        $this->excludedHosts = array_map('strtolower', array_values($excludedHosts));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if (FiberContext::isUnbound() || !$this->isEnabled() || $this->inFlight || $this->isExcluded(UrlParts::absolute($url, $options['base_uri'] ?? $this->baseUri)) || true === Context::getCurrent()->get(RequestTracer::inFlightKey())) {
            return $this->client->request($method, $url, $options);
        }

        $parsedUrl = parse_url($url);
        // Scheme-relative URLs also need enrichment: url.full must end up absolute.
        $hadHost = \is_array($parsedUrl) && isset($parsedUrl['host'], $parsedUrl['scheme']);

        $attributeUrl = $url;
        $baseUri = isset($options['base_uri']) && \is_string($options['base_uri']) ? $options['base_uri'] : $this->baseUri;
        if (!$hadHost && null !== $baseUri) {
            $attributeUrl = UrlParts::join($baseUri, $url);
            $joined = parse_url($attributeUrl);
            $parsedUrl = \is_array($joined) ? $joined : $parsedUrl;
        }

        $normalizedMethod = HttpMethodResolver::normalize($method);

        $spanBuilder = $this->getTracer()
            ->spanBuilder(HttpMethodResolver::spanNameMethod($method))
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD, $normalizedMethod)
            ->setAttribute(UrlAttributes::URL_FULL, UrlSanitizer::sanitizeUrl($attributeUrl));

        if ([] !== $this->capturedRequestHeaders && \is_array($options['headers'] ?? null)) {
            $headers = self::headersByName($options['headers']);
            $spanBuilder->setAttributes(CapturedHeaders::attributes(CapturedHeaders::REQUEST, array_values($this->capturedRequestHeaders), static fn (string $name): array => CapturedHeaders::fromArray($headers, $name)));
        }

        if ($normalizedMethod !== $method) {
            $spanBuilder->setAttribute(HttpAttributes::HTTP_REQUEST_METHOD_ORIGINAL, $method);
        }

        $counter = \is_array($options['extra'] ?? null) ? ($options['extra'][ResendCounter::OPTION] ?? null) : null;
        if ($counter instanceof ResendCounter && ($resendCount = $counter->next()) > 0) {
            $spanBuilder->setAttribute(HttpAttributes::HTTP_REQUEST_RESEND_COUNT, $resendCount);
        }

        if (\is_array($parsedUrl)) {
            if (null !== ($host = UrlParts::host($parsedUrl))) {
                $spanBuilder->setAttribute(ServerAttributes::SERVER_ADDRESS, $host);

                $port = UrlParts::port($parsedUrl);
                if (null !== $port) {
                    $spanBuilder->setAttribute(ServerAttributes::SERVER_PORT, $port);
                }
            }
            if (isset($parsedUrl['scheme'])) {
                $spanBuilder->setAttribute(UrlAttributes::URL_SCHEME, $parsedUrl['scheme']);
            }
        }

        $parent = $counter instanceof ResendCounter && null !== $counter->parent ? $counter->parent : Context::getCurrent();
        $span = $spanBuilder->setParent($parent)->startSpan();
        $context = $span->storeInContext($parent);

        if (null !== $this->baggage) {
            self::removeBaggage($options);
        }
        if (self::isPropagatedTo(\is_array($parsedUrl) ? $parsedUrl['host'] ?? '' : '', array_values($this->propagateTo))) {
            $options['headers'] ??= [];
            Globals::propagator()->inject($options['headers'], HeadersPropagationSetter::instance(), $this->baggage?->filtered($context, [] !== $this->propagateTo) ?? $context);
        }

        $scope = $context->activate();
        $this->inFlight = true;

        try {
            try {
                $response = $this->client->request($method, $url, $options);
            } catch (\Throwable $e) {
                SpanFailure::record($span, $e);
                $span->end();

                throw $e;
            }
        } finally {
            $scope->detach();
            $this->inFlight = false;
        }

        // Base-derived attributes are a fallback; the effective URL still refines them at finalize.
        return new TracedResponse($response, $span, $hadHost, array_values($this->capturedResponseHeaders));
    }

    /**
     * The "headers" option holds name => value(s) pairs, "Name: value" lines, or both.
     *
     * @param array<mixed> $headers
     *
     * @return array<string, list<mixed>>
     */
    private static function headersByName(array $headers): array
    {
        $byName = [];
        foreach ($headers as $name => $value) {
            foreach (\is_array($value) ? $value : [$value] as $line) {
                if (\is_string($name)) {
                    $byName[strtolower($name)][] = $line;
                } elseif (\is_string($line) && str_contains($line, ':')) {
                    [$lineName, $lineValue] = explode(':', $line, 2);
                    $byName[strtolower(trim($lineName))][] = trim($lineValue);
                }
            }
        }

        return $byName;
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        if ($responses instanceof ResponseInterface) {
            $responses = [$responses];
        }

        $tracedMap = new \SplObjectStorage();
        $underlyingResponses = [];

        foreach ($responses as $response) {
            if ($response instanceof TracedResponse) {
                $inner = $response->getInnerResponse();
                $tracedMap[$inner] = $response;
                $underlyingResponses[] = $inner;
            } else {
                $tracedMap[$response] = $response;
                $underlyingResponses[] = $response;
            }
        }

        return new ResponseStream((function () use ($tracedMap, $underlyingResponses, $timeout) {
            foreach ($this->client->stream($underlyingResponses, $timeout) as $response => $chunk) {
                $traced = $tracedMap[$response];
                if ($traced instanceof TracedResponse) {
                    try {
                        if (StreamedChunk::isLast($chunk)) {
                            $traced->finalizeFromStream();
                        }
                    } catch (\Throwable $e) {
                        $traced->finalizeStreamError($e);
                    }
                }
                yield $traced => $chunk;
            }
        })());
    }

    /**
     * @param array<string, mixed> $options
     */
    public function withOptions(array $options): static
    {
        if (null !== $this->baggage) {
            self::removeBaggage($options);
        }
        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);

        if (\array_key_exists('base_uri', $options)) {
            $clone->baseUri = \is_string($options['base_uri']) ? $options['base_uri'] : null;
        }

        return $clone;
    }

    /** @param array<string, mixed> $options */
    private static function removeBaggage(array &$options): void
    {
        if (!\is_array($options['headers'] ?? null)) {
            return;
        }
        foreach ($options['headers'] as $key => $value) {
            if ((\is_string($key) && 0 === strcasecmp(trim($key), 'baggage'))
                || (\is_int($key) && \is_string($value) && preg_match('/^\s*baggage\s*:/i', $value))) {
                unset($options['headers'][$key]);
            }
        }
    }

    public function reset(): void
    {
        $this->resetTracer();
        $this->resetHostExclusion();
        $this->inFlight = false;

        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }
}
