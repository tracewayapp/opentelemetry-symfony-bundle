<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command;

use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsPartialSuccess;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceRequest;
use Opentelemetry\Proto\Collector\Logs\V1\ExportLogsServiceResponse;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsPartialSuccess;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceRequest;
use Opentelemetry\Proto\Collector\Metrics\V1\ExportMetricsServiceResponse;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Traceway\OpenTelemetryBundle\Command\TestExportCommand;
use Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Support\CheckTestHelper;

final class MultiSignalExportTest extends TestCase
{
    private const JSON = ['response_headers' => ['content-type: application/json']];
    private const PROTOBUF = ['response_headers' => ['content-type: application/x-protobuf']];

    public function testAllSignalsUseTheirOwnSettingsAndShareASyntheticTrace(): void
    {
        $traces = new MockResponse('{}', self::JSON);
        $metrics = new MockResponse('{}', self::JSON);
        $logs = new MockResponse('{"partialSuccess":{"errorMessage":"private"}}', self::JSON);
        $http = new MockHttpClient([$traces, $metrics, $logs]);
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub([
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json',
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://collector.test/otlp/',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'Authorization=Bearer%20shared-private',
            'OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'https://logs.test/private',
            'OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'api-key=logs-private',
            'OTEL_EXPORTER_OTLP_METRICS_CERTIFICATE' => 'private.pem',
            'OTEL_RESOURCE_ATTRIBUTES' => 'secret=private',
        ]), $http));

        self::assertSame(0, $tester->execute(['--signal' => 'all', '--format' => 'json'], ['decorated' => true]));
        self::assertSame(3, $http->getRequestsCount());
        self::assertSame('https://collector.test/otlp/v1/traces', $traces->getRequestUrl());
        self::assertSame('https://collector.test/otlp/v1/metrics', $metrics->getRequestUrl());
        self::assertSame('https://logs.test/private', $logs->getRequestUrl());
        self::assertContains('Authorization: Bearer shared-private', $metrics->getRequestOptions()['headers']);
        self::assertSame('private.pem', $metrics->getRequestOptions()['cafile']);
        self::assertContains('api-key: logs-private', $logs->getRequestOptions()['headers']);
        self::assertNotContains('Authorization: Bearer shared-private', $logs->getRequestOptions()['headers']);
        self::assertStringNotContainsString('private', $tester->getDisplay());
        $details = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR)['details'];
        self::assertSame('accepted', $details['metrics.status']);
        self::assertTrue($details['logs.warning']);

        $span = $this->payload($traces)['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
        $point = $this->payload($metrics)['resourceMetrics'][0]['scopeMetrics'][0]['metrics'][0]['gauge']['dataPoints'][0];
        $log = $this->payload($logs)['resourceLogs'][0]['scopeLogs'][0]['logRecords'][0];
        self::assertSame($details['traces.trace_id'], $span['traceId']);
        self::assertSame('1', $point['asInt']);
        foreach ([$log, $point['exemplars'][0]] as $related) {
            self::assertSame($span['traceId'], $related['traceId']);
            self::assertSame($span['spanId'], $related['spanId']);
        }
    }

    public function testSingleSignalProbeOmitsDanglingTraceReferences(): void
    {
        foreach (['logs', 'metrics'] as $signal) {
            $response = new MockResponse('{}', self::JSON);
            $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub([
                'OTEL_TRACES_EXPORTER' => 'none',
                'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc',
                'OTEL_EXPORTER_OTLP_'.strtoupper($signal).'_PROTOCOL' => 'http/json',
            ]), new MockHttpClient($response)));
            self::assertSame(0, $tester->execute(['--signal' => $signal]));
            self::assertSame('http://localhost:4318/v1/'.$signal, $response->getRequestUrl());
            self::assertStringNotContainsString('traceId', $response->getRequestOptions()['body']);
            self::assertStringNotContainsString('spanId', $response->getRequestOptions()['body']);
            self::assertStringNotContainsString('trace_id', $tester->getDisplay());
        }
    }

    public function testPreflightValidatesEverySignalBeforeContactingAnyReceiver(): void
    {
        $http = new MockHttpClient();
        foreach ([
            ['OTEL_LOGS_EXPORTER' => 'none'],
            ['OTEL_EXPORTER_OTLP_METRICS_PROTOCOL' => 'grpc'],
            ['OTEL_EXPORTER_OTLP_LOGS_HEADERS' => 'private'],
            ['OTEL_EXPORTER_OTLP_LOGS_ENDPOINT' => 'file:///private'],
        ] as $env) {
            $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub($env + ['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json']), $http));
            self::assertSame(1, $tester->execute(['--signal' => 'all']));
            self::assertStringNotContainsString('private', $tester->getDisplay());
        }
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub(['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json']), $http));
        self::assertSame(2, $tester->execute(['--signal' => 'unsupported']));
        self::assertSame(0, $tester->execute(['--skip-network' => true, '--signal' => 'all', '--format' => 'json']));
        $details = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR)['details'];
        self::assertTrue($details['skipped']);
        foreach (['traces', 'metrics', 'logs'] as $signal) {
            self::assertSame('skipped', $details[$signal.'.status']);
        }
        self::assertSame(0, $http->getRequestsCount());
    }

    public function testMixedResultsReportEverySignalAndFailTheCommand(): void
    {
        $http = new MockHttpClient([
            new MockResponse('{}', self::JSON),
            new MockResponse('{"partialSuccess":{"rejectedDataPoints":"1","errorMessage":"private"}}', self::JSON),
            new MockResponse('{"partialSuccess":{"rejectedLogRecords":1}}', self::JSON),
        ]);
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub(['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json']), $http));
        self::assertSame(1, $tester->execute(['--signal' => 'all', '--format' => 'json']));
        $details = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR)['details'];
        self::assertSame(3, $http->getRequestsCount());
        self::assertSame('accepted', $details['traces.status']);
        self::assertSame('failed', $details['metrics.status']);
        self::assertSame('failed', $details['logs.status']);
        self::assertStringNotContainsString('private', $tester->getDisplay());
    }

    public function testProtobufPayloadsAndSignalSpecificPartialRejections(): void
    {
        if (!class_exists(ExportTraceServiceRequest::class)) {
            self::markTestSkipped('Install open-telemetry/exporter-otlp to test protobuf.');
        }
        $metricFailure = new ExportMetricsServiceResponse(['partial_success' => new ExportMetricsPartialSuccess(['rejected_data_points' => 1])]);
        $logFailure = new ExportLogsServiceResponse(['partial_success' => new ExportLogsPartialSuccess(['rejected_log_records' => 1])]);
        $traces = new MockResponse('', self::PROTOBUF);
        $metrics = new MockResponse($metricFailure->serializeToString(), self::PROTOBUF);
        $logs = new MockResponse($logFailure->serializeToString(), self::PROTOBUF);
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub([]), new MockHttpClient([$traces, $metrics, $logs])));
        self::assertSame(1, $tester->execute(['--signal' => 'all', '--format' => 'json']));
        $details = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR)['details'];
        self::assertStringContainsString('rejected', $details['metrics.message']);
        self::assertStringContainsString('rejected', $details['logs.message']);

        $request = new ExportTraceServiceRequest();
        $request->mergeFromString($traces->getRequestOptions()['body']);
        $span = $request->getResourceSpans()[0]->getScopeSpans()[0]->getSpans()[0];
        $request = new ExportMetricsServiceRequest();
        $request->mergeFromString($metrics->getRequestOptions()['body']);
        $gauge = $request->getResourceMetrics()[0]->getScopeMetrics()[0]->getMetrics()[0]->getGauge();
        $request = new ExportLogsServiceRequest();
        $request->mergeFromString($logs->getRequestOptions()['body']);
        $log = $request->getResourceLogs()[0]->getScopeLogs()[0]->getLogRecords()[0];
        self::assertSame('Traceway export probe', $log->getBody()->getStringValue());
        self::assertSame(1, $gauge->getDataPoints()[0]->getAsInt());
        foreach ([$log, $gauge->getDataPoints()[0]->getExemplars()[0]] as $related) {
            self::assertSame($span->getTraceId(), $related->getTraceId());
            self::assertSame($span->getSpanId(), $related->getSpanId());
        }
    }

    /** @return array<string, mixed> */
    private function payload(MockResponse $response): array
    {
        $options = $response->getRequestOptions();
        self::assertStringNotContainsString('private', $options['body']);
        self::assertSame(0, $options['max_redirects']);

        return json_decode($options['body'], true, 32, \JSON_THROW_ON_ERROR);
    }
}
