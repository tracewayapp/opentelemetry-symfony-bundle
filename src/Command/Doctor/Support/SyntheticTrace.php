<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Support;

use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceRequest;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceResponse;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceRequest;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceResponse;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceResponse;
use Opentelemetry\Proto\Common\V1\AnyValue;
use Opentelemetry\Proto\Common\V1\InstrumentationScope;
use Opentelemetry\Proto\Common\V1\KeyValue;
use Opentelemetry\Proto\Logs\V1\LogRecord;
use Opentelemetry\Proto\Logs\V1\ResourceLogs;
use Opentelemetry\Proto\Logs\V1\ScopeLogs;
use Opentelemetry\Proto\Metrics\V1\Exemplar;
use Opentelemetry\Proto\Metrics\V1\Gauge;
use Opentelemetry\Proto\Metrics\V1\Metric;
use Opentelemetry\Proto\Metrics\V1\NumberDataPoint;
use Opentelemetry\Proto\Metrics\V1\ResourceMetrics;
use Opentelemetry\Proto\Metrics\V1\ScopeMetrics;
use Opentelemetry\Proto\Resource\V1\Resource;
use Opentelemetry\Proto\Trace\V1\ResourceSpans;
use Opentelemetry\Proto\Trace\V1\ScopeSpans;
use Opentelemetry\Proto\Trace\V1\Span;
use Traceway\OpenTelemetryBundle\Command\Support\ExportSignal;

/** @internal A fixed OTLP span, gauge and log without application metadata. Only the combined probe links them. */
final class SyntheticTrace
{
    public const METRIC = 'traceway.test_export';
    public const LOG = 'Traceway export probe';

    private const NAME = 'traceway.test-export';
    private const SERVICE = 'traceway-test';
    private const SCOPE = 'traceway.cli';

    private readonly string $id;
    private readonly string $spanId;
    private readonly int $now;

    public function __construct(private readonly bool $correlate = false)
    {
        $this->id = random_bytes(16);
        $this->spanId = random_bytes(8);
        $this->now = (int) (microtime(true) * 1e9);
    }

    public function traceId(): string
    {
        return bin2hex($this->id);
    }

    public function encode(bool $json, ExportSignal $signal = ExportSignal::Traces): string
    {
        return $json ? $this->json($signal) : $this->protobuf($signal);
    }

    private function json(ExportSignal $signal): string
    {
        $ids = ['traceId' => $this->traceId(), 'spanId' => bin2hex($this->spanId)];
        $point = ['timeUnixNano' => (string) $this->now, 'asInt' => '1'];
        if ($this->correlate) {
            $point['exemplars'] = [$point + $ids];
        }
        [$group, $records] = match ($signal) {
            ExportSignal::Traces => ['Spans', ['spans' => [$ids + [
                'name' => self::NAME,
                'kind' => 1,
                'flags' => 1,
                'startTimeUnixNano' => (string) ($this->now - 1000),
                'endTimeUnixNano' => (string) $this->now,
            ]]]],
            ExportSignal::Metrics => ['Metrics', ['metrics' => [[
                'name' => self::METRIC,
                'unit' => '1',
                'gauge' => ['dataPoints' => [$point]],
            ]]]],
            ExportSignal::Logs => ['Logs', ['logRecords' => [[
                'timeUnixNano' => (string) $this->now,
                'severityNumber' => 9,
                'severityText' => 'INFO',
                'body' => ['stringValue' => self::LOG],
            ] + ($this->correlate ? $ids + ['flags' => 1] : [])]]],
        };

        return json_encode(['resource'.$group => [[
            'resource' => ['attributes' => [['key' => 'service.name', 'value' => ['stringValue' => self::SERVICE]]]],
            'scope'.$group => [['scope' => ['name' => self::SCOPE]] + $records],
        ]]], \JSON_THROW_ON_ERROR);
    }

    private function protobuf(ExportSignal $signal): string
    {
        // Build binary messages directly. The pure PHP Protobuf JSON decoder requires BCMath.
        $service = new KeyValue(['key' => 'service.name', 'value' => new AnyValue(['string_value' => self::SERVICE])]);
        $resource = new Resource(['attributes' => [$service]]);
        $scope = new InstrumentationScope(['name' => self::SCOPE]);
        $ids = ['trace_id' => $this->id, 'span_id' => $this->spanId];
        if (ExportSignal::Metrics === $signal) {
            $point = ['time_unix_nano' => $this->now, 'as_int' => 1];
            if ($this->correlate) {
                $point['exemplars'] = [new Exemplar($point + $ids)];
            }
            $gauge = new Gauge(['data_points' => [new NumberDataPoint($point)]]);
            $metric = new Metric(['name' => self::METRIC, 'unit' => '1', 'gauge' => $gauge]);
            $metrics = new ScopeMetrics(['scope' => $scope, 'metrics' => [$metric]]);
            $batch = new ResourceMetrics(['resource' => $resource, 'scope_metrics' => [$metrics]]);

            return (new ExportMetricsServiceRequest(['resource_metrics' => [$batch]]))->serializeToString();
        }

        if (ExportSignal::Logs === $signal) {
            $record = new LogRecord([
                'time_unix_nano' => $this->now,
                'severity_number' => 9,
                'severity_text' => 'INFO',
                'body' => new AnyValue(['string_value' => self::LOG]),
            ] + ($this->correlate ? $ids + ['flags' => 1] : []));
            $logs = new ScopeLogs(['scope' => $scope, 'log_records' => [$record]]);
            $batch = new ResourceLogs(['resource' => $resource, 'scope_logs' => [$logs]]);

            return (new ExportLogsServiceRequest(['resource_logs' => [$batch]]))->serializeToString();
        }

        $span = new Span($ids + [
            'name' => self::NAME,
            'kind' => 1,
            'flags' => 1,
            'start_time_unix_nano' => $this->now - 1000,
            'end_time_unix_nano' => $this->now,
        ]);
        $spans = new ScopeSpans(['scope' => $scope, 'spans' => [$span]]);
        $batch = new ResourceSpans(['resource' => $resource, 'scope_spans' => [$spans]]);

        return (new ExportTraceServiceRequest(['resource_spans' => [$batch]]))->serializeToString();
    }

    /** @return array{bool, bool} Receiver acceptance and presence of a warning. */
    public static function acknowledgement(string $body, bool $json, ExportSignal $signal = ExportSignal::Traces): array
    {
        if (!$json) {
            $response = match ($signal) {
                ExportSignal::Traces => new ExportTraceServiceResponse(),
                ExportSignal::Metrics => new ExportMetricsServiceResponse(),
                ExportSignal::Logs => new ExportLogsServiceResponse(),
            };
            $response->mergeFromString($body);
            $rejected = match (true) {
                $response instanceof ExportTraceServiceResponse => $response->getPartialSuccess()?->getRejectedSpans(),
                $response instanceof ExportMetricsServiceResponse => $response->getPartialSuccess()?->getRejectedDataPoints(),
                default => $response->getPartialSuccess()?->getRejectedLogRecords(),
            };

            return [0 === (int) $rejected, '' !== (string) $response->getPartialSuccess()?->getErrorMessage()];
        }

        $response = json_decode($body, false, 16, \JSON_THROW_ON_ERROR);
        if (!\is_object($response) || [] !== array_diff(array_keys((array) $response), ['partialSuccess'])) {
            throw new \UnexpectedValueException('Invalid OTLP response.');
        }
        $field = match ($signal) {
            ExportSignal::Traces => 'rejectedSpans',
            ExportSignal::Metrics => 'rejectedDataPoints',
            ExportSignal::Logs => 'rejectedLogRecords',
        };
        $partial = $response->partialSuccess ?? new \stdClass();
        if (!\is_object($partial) || !\is_string($partial->errorMessage ?? '') || [] !== array_diff(array_keys((array) $partial), [$field, 'errorMessage'])) {
            throw new \UnexpectedValueException('Invalid OTLP partial success.');
        }

        return [\in_array($partial->{$field} ?? 0, [0, '0'], true), '' !== ($partial->errorMessage ?? '')];
    }
}
