<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Support;

use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceResponse;
use Opentelemetry\Proto\Common\V1\AnyValue;
use Opentelemetry\Proto\Common\V1\InstrumentationScope;
use Opentelemetry\Proto\Common\V1\KeyValue;
use Opentelemetry\Proto\Resource\V1\Resource;
use Opentelemetry\Proto\Trace\V1\ResourceSpans;
use Opentelemetry\Proto\Trace\V1\ScopeSpans;
use Opentelemetry\Proto\Trace\V1\Span;

/** @internal A single OTLP span with no application resource, scope, context or processor state. */
final class SyntheticTrace
{
    private const NAME = 'traceway.test-export';
    private const SERVICE = 'traceway-test';
    private const SCOPE = 'traceway.cli';

    private readonly string $id;

    public function __construct()
    {
        $this->id = random_bytes(16);
    }

    public function traceId(): string
    {
        return bin2hex($this->id);
    }

    public function encode(bool $json): string
    {
        $spanId = random_bytes(8);
        $now = (int) (microtime(true) * 1e9);
        $fields = ['name' => self::NAME, 'kind' => 1, 'flags' => 1];
        if ($json) {
            $span = $fields + [
                'traceId' => $this->traceId(),
                'spanId' => bin2hex($spanId),
                'startTimeUnixNano' => (string) ($now - 1000),
                'endTimeUnixNano' => (string) $now,
            ];

            return json_encode(['resourceSpans' => [[
                'resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => self::SERVICE]]]],
                'scopeSpans' => [['scope' => ['name' => self::SCOPE], 'spans' => [$span]]],
            ]]], \JSON_THROW_ON_ERROR);
        }

        // Build binary messages directly. The pure PHP Protobuf JSON decoder requires BCMath.
        $span = new Span($fields + [
            'trace_id' => $this->id,
            'span_id' => $spanId,
            'start_time_unix_nano' => $now - 1000,
            'end_time_unix_nano' => $now,
        ]);
        $service = new KeyValue(['key' => 'service.name', 'value' => new AnyValue(['string_value' => self::SERVICE])]);
        $scope = new ScopeSpans(['scope' => new InstrumentationScope(['name' => self::SCOPE]), 'spans' => [$span]]);
        $resource = new ResourceSpans(['resource' => new Resource(['attributes' => [$service]]), 'scope_spans' => [$scope]]);
        $request = new ExportTraceServiceRequest(['resource_spans' => [$resource]]);

        return $request->serializeToString();
    }

    /** @return array{bool, bool} Receiver acceptance and presence of a warning. */
    public static function acknowledgement(string $body, bool $json): array
    {
        if (!$json) {
            $response = new ExportTraceServiceResponse();
            $response->mergeFromString($body);
            $partial = $response->getPartialSuccess();

            return [0 === (int) $partial?->getRejectedSpans(), '' !== (string) $partial?->getErrorMessage()];
        }

        $response = json_decode($body, false, 16, \JSON_THROW_ON_ERROR);
        if (!\is_object($response) || [] !== array_diff(array_keys((array) $response), ['partialSuccess'])) {
            throw new \UnexpectedValueException('Invalid OTLP response.');
        }
        $partial = $response->partialSuccess ?? new \stdClass();
        if (!\is_object($partial) || !\is_string($partial->errorMessage ?? '')) {
            throw new \UnexpectedValueException('Invalid OTLP partial success.');
        }

        return [\in_array($partial->rejectedSpans ?? 0, [0, '0'], true), '' !== ($partial->errorMessage ?? '')];
    }
}
