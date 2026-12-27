<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command;

use Opentelemetry\Proto\Collector\Trace\V1\ExportTracePartialSuccess;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Traceway\OpenTelemetryBundle\Command\TestExportCommand;
use Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Support\CheckTestHelper;

final class TestExportCommandTest extends TestCase
{
    public function testJsonProbeSendsOneSpanAndUsesSignalSpecificOptionsWithoutPrintingCredentials(): void
    {
        $response = new MockResponse('{"partialSuccess":{"errorMessage":"private-warning"}}', ['response_headers' => ['content-type: application/json; charset=utf-8']]);
        $http = new MockHttpClient($response);
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://wrong.invalid',
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'X-Ignored=private',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://receiver.test/private?api_key=private',
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'http/json',
            'OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 'Authorization=Bearer%20private,Content-Type=other',
            'OTEL_EXPORTER_OTLP_TRACES_CERTIFICATE' => 'private-ca.pem',
            'OTEL_RESOURCE_ATTRIBUTES' => 'tenant=private',
        ]), $http));

        self::assertSame(0, $tester->execute(['--format' => 'json', '--timeout' => '0.5'], ['decorated' => true]));
        self::assertSame(1, $http->getRequestsCount());
        self::assertSame('POST', $response->getRequestMethod());
        self::assertSame('https://receiver.test/private?api_key=private', $response->getRequestUrl());
        $options = $response->getRequestOptions();
        self::assertContains('Authorization: Bearer private', $options['headers']);
        self::assertContains('Content-Type: application/json', $options['headers']);
        self::assertNotContains('X-Ignored: private', $options['headers']);
        self::assertSame('private-ca.pem', $options['cafile']);
        self::assertSame(0, $options['max_redirects']);
        self::assertSame(0.5, $options['timeout']);
        self::assertSame(0.5, $options['max_duration']);
        self::assertStringNotContainsString('private', $options['body']);
        self::assertStringNotContainsString('private', $tester->getDisplay());
        $report = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertTrue($report['details']['warning']);
        $resources = json_decode($options['body'], true, 16, \JSON_THROW_ON_ERROR)['resourceSpans'];
        self::assertCount(1, $resources);
        self::assertSame('traceway-test', $resources[0]['resource']['attributes'][0]['value']['stringValue']);
        $spans = $resources[0]['scopeSpans'][0]['spans'];
        self::assertCount(1, $spans);
        self::assertSame('traceway.test-export', $spans[0]['name']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $spans[0]['traceId']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{16}$/', $spans[0]['spanId']);
        self::assertSame($report['details']['trace_id'], $spans[0]['traceId']);
    }

    public function testProtobufProbeDecodesAnEmptySuccessAndRejectsPartialFailure(): void
    {
        if (!class_exists(ExportTraceServiceRequest::class)) {
            self::markTestSkipped('Install open-telemetry/exporter-otlp to test protobuf.');
        }
        $partial = new ExportTraceServiceResponse([
            'partial_success' => new ExportTracePartialSuccess(['rejected_spans' => 1, 'error_message' => 'private']),
        ]);
        $options = ['response_headers' => ['content-type: application/x-protobuf']];
        $response = new MockResponse('', $options);
        $http = new MockHttpClient([$response, new MockResponse($partial->serializeToString(), $options)]);
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub([]), $http));

        self::assertSame(0, $tester->execute([]));
        $request = new ExportTraceServiceRequest();
        $request->mergeFromString($response->getRequestOptions()['body']);
        $span = $request->getResourceSpans()[0]->getScopeSpans()[0]->getSpans()[0];
        self::assertSame('traceway.test-export', $span->getName());
        self::assertSame('http://localhost:4318/v1/traces', $response->getRequestUrl());
        self::assertStringContainsString(bin2hex($span->getTraceId()), $tester->getDisplay());
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('rejected', $tester->getDisplay());
        self::assertStringNotContainsString('private', $tester->getDisplay());
    }

    #[DataProvider('unsuccessfulResponses')]
    public function testDoesNotClaimDeliveryOrDiscloseReceiverDetails(int $status, string $body, string $type, ?string $hint = null): void
    {
        $http = new MockHttpClient(new MockResponse($body, ['http_code' => $status, 'response_headers' => ['content-type: '.$type, 'Location: https://example.invalid/private']]));
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub(['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json']), $http));

        self::assertSame(1, $tester->execute(['--format' => 'json']));
        self::assertSame(1, $http->getRequestsCount());
        self::assertStringNotContainsString('private', $tester->getDisplay());
        $report = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['exit_code']);
        self::assertSame($status, $report['details']['http_status']);
        self::assertArrayNotHasKey('trace_id', $report['details']);
        if (null !== $hint) {
            self::assertStringContainsString($hint, $report['message']);
        }
    }

    /** @return iterable<string, array{int, string, string, 3?: string}> */
    public static function unsuccessfulResponses(): iterable
    {
        yield 'redirect' => [307, 'private', 'text/plain'];
        yield 'unauthorized' => [401, 'private', 'application/json', 'credentials'];
        yield 'missing path' => [404, 'private', 'text/html', 'endpoint'];
        yield 'unsupported encoding' => [415, 'private', 'text/plain', 'protocol'];
        yield 'unavailable' => [503, 'private', 'text/plain', 'capacity'];
        yield 'missing acknowledgement' => [204, '', 'application/json'];
        yield 'wrong protocol' => [200, '{}', 'text/html'];
        yield 'invalid body' => [200, 'private', 'application/json'];
        yield 'error' => [200, '{"error":"private"}', 'application/json'];
        yield 'invalid partial success' => [200, '{"partialSuccess":"private"}', 'application/json'];
        yield 'partial rejection' => [200, '{"partialSuccess":{"rejectedSpans":"1","errorMessage":"private"}}', 'application/json'];
        yield 'too large' => [200, '{}'.str_repeat(' ', 65536), 'application/json'];
    }

    public function testTransportFailureNeverPrintsExceptionText(): void
    {
        $http = new MockHttpClient(static function (): never {
            throw new TransportException('private response');
        });
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub(['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json']), $http));
        self::assertSame(1, $tester->execute([]));
        self::assertStringNotContainsString('private', $tester->getDisplay());
    }

    public function testDryRunAndInvalidInputDoNotSendAnything(): void
    {
        $http = new MockHttpClient();
        $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub(['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json']), $http));
        self::assertSame(0, $tester->execute(['--skip-network' => true]));
        self::assertStringContainsString('No span was sent', $tester->getDisplay());
        foreach (['0', '-1', '31', '1e999', 'soon'] as $timeout) {
            self::assertSame(2, $tester->execute(['--timeout' => $timeout]));
        }
        self::assertSame(2, $tester->execute(['--format' => 'xml']));
        foreach ([
            ['OTEL_CONFIG_FILE' => 'private'],
            ['OTEL_SDK_DISABLED' => 'true'],
            ['OTEL_TRACES_EXPORTER' => 'none'],
            ['OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'file:///private'],
            ['OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 'Authorization=private%0D%0AInjected%3Atrue'],
            ['OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 'private'],
            ['OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'grpc'],
            ['OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'private'],
        ] as $env) {
            $tester = new CommandTester(new TestExportCommand(CheckTestHelper::envStub($env + ['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json']), $http));
            self::assertSame(1, $tester->execute([]));
            self::assertStringNotContainsString('private', $tester->getDisplay());
        }
        self::assertSame(0, $http->getRequestsCount());
    }
}
