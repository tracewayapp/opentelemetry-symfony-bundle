<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Check\Connectivity;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Connectivity\OtlpEndpointReachabilityCheck;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\NetworkCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Status;
use Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Support\CheckTestHelper;

final class OtlpEndpointReachabilityCheckTest extends TestCase
{
    public function testImplementsNetworkCheckInterface(): void
    {
        self::assertInstanceOf(NetworkCheckInterface::class, new OtlpEndpointReachabilityCheck());
    }

    public function testSkippedWhenExporterIsNotOtlp(): void
    {
        $check = new OtlpEndpointReachabilityCheck(new MockHttpClient());
        $result = $check->run(CheckTestHelper::context([
            'OTEL_TRACES_EXPORTER' => 'console',
        ]));

        self::assertSame(Status::Skipped, $result->status);
    }

    public function testSendsAnEmptyExportAsTheSdkWould(): void
    {
        $sent = null;
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = [$method, $url, $options['body'], $options['headers']];

            return new MockResponse('{}', ['http_code' => 200]);
        });

        $result = (new OtlpEndpointReachabilityCheck($http))->run(CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://otlp.example.com:4318/',
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'Authorization=Bearer%20token,x-project=shop',
        ]));

        self::assertSame(Status::Ok, $result->status);
        self::assertIsArray($sent);
        self::assertSame(['POST', 'https://otlp.example.com:4318/v1/traces', '{"resourceSpans":[]}'], \array_slice($sent, 0, 3));
        self::assertContains('Authorization: Bearer token', $sent[3]);
        self::assertContains('x-project: shop', $sent[3]);
        self::assertStringNotContainsString('token', json_encode($result->details, \JSON_THROW_ON_ERROR));
    }

    public function testUnsetEndpointIsProbedAtTheSdkDefault(): void
    {
        $result = (new OtlpEndpointReachabilityCheck(new MockHttpClient(new MockResponse())))->run(CheckTestHelper::context([]));

        self::assertSame('http://localhost:4318/v1/traces', $result->details['probe_url']);
    }

    public function testProbeUsesTheSdkPathAndSignalSpecificProtocolAndHeaders(): void
    {
        $http = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertSame('https://collector.example.org/otel/v1/traces', $url);
            self::assertSame('{"resourceSpans":[]}', $options['body']);
            self::assertContains('Authorization: Bearer shop', $options['headers']);
            self::assertNotContains('X-Generic: ignored', $options['headers']);

            return new MockResponse('{}');
        });
        $result = (new OtlpEndpointReachabilityCheck($http))->run(CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://collector.example.org/otel/?token=private',
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc',
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'HTTP/JSON',
            'OTEL_EXPORTER_OTLP_HEADERS' => 'X-Generic=ignored',
            'OTEL_EXPORTER_OTLP_TRACES_HEADERS' => 'Authorization=Bearer%20shop',
        ]));

        self::assertSame(Status::Ok, $result->status);
        self::assertStringNotContainsString('private', json_encode($result, \JSON_THROW_ON_ERROR));
    }

    public function testMalformedHeadersStopTheProbeWithoutRevealingCredentials(): void
    {
        $http = new MockHttpClient();
        $result = (new OtlpEndpointReachabilityCheck($http))->run(CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_HEADERS' => 'Authorization=Bearer%20shop,private',
        ]));
        self::assertSame(0, $http->getRequestsCount());
        self::assertSame(Status::Error, $result->status);
        self::assertStringNotContainsString('private', json_encode($result, \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('refusals')]
    public function testAnAnswerThatFailsRealExportsIsNotOk(int $statusCode, Status $expected, string $hint): void
    {
        $result = (new OtlpEndpointReachabilityCheck(new MockHttpClient(new MockResponse('', ['http_code' => $statusCode]))))->run(CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://otlp.example.com:4318',
        ]));

        self::assertSame($expected, $result->status);
        self::assertStringContainsString($hint, (string) $result->remediation);
    }

    /** @return iterable<string, array{int, Status, string}> */
    public static function refusals(): iterable
    {
        yield 'credentials' => [401, Status::Error, 'OTEL_EXPORTER_OTLP_HEADERS'];
        yield 'path' => [404, Status::Error, '/v1/traces'];
        yield 'protocol' => [415, Status::Error, 'OTEL_EXPORTER_OTLP_PROTOCOL'];
        yield 'redirect' => [301, Status::Error, 'final URL'];
        yield 'overload' => [503, Status::Warning, 'logs of the collector'];
    }

    public function testErrorOnTransportException(): void
    {
        $http = new MockHttpClient(static function (): MockResponse {
            throw new TransportException('Could not resolve host with private credentials');
        });
        $check = new OtlpEndpointReachabilityCheck($http);

        $result = $check->run(CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://private:private@nope.invalid:4318/private?custom=private',
        ]));

        self::assertSame(Status::Error, $result->status);
        self::assertStringContainsString('Could not resolve host', $result->message);
        self::assertStringNotContainsString('private', json_encode($result, \JSON_THROW_ON_ERROR));
        self::assertNotNull($result->remediation);
    }

    public function testDisabledSdkOrBundleNeverContactsTheReceiver(): void
    {
        $client = new MockHttpClient();
        $check = new OtlpEndpointReachabilityCheck($client);
        self::assertSame(Status::Skipped, $check->run(CheckTestHelper::context(['OTEL_SDK_DISABLED' => 'true']))->status);
        self::assertSame(Status::Skipped, $check->run(CheckTestHelper::context(params: ['open_telemetry.enabled' => false]))->status);
        self::assertSame(0, $client->getRequestsCount());
    }

    public function testSignalSpecificEndpointOverridesGeneric(): void
    {
        $capturedUrl = null;
        $http = new MockHttpClient(static function (string $method, string $url) use (&$capturedUrl): MockResponse {
            $capturedUrl = $url;

            return new MockResponse('', ['http_code' => 200]);
        });

        $check = new OtlpEndpointReachabilityCheck($http);
        $check->run(CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'https://generic.example.com:4318',
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => 'https://traces.example.com:4318',
        ]));

        self::assertSame('https://traces.example.com:4318/', $capturedUrl, 'used as it is, without /v1/traces');
    }

    public function testGrpcEndpointIsProbedOverTcpAndReportedReachable(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($server, $error);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        try {
            $result = (new OtlpEndpointReachabilityCheck())->run(CheckTestHelper::context([
                'OTEL_EXPORTER_OTLP_ENDPOINT' => '127.0.0.1:'.$port,
                'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc',
            ]));
        } finally {
            fclose($server);
        }

        self::assertSame(Status::Ok, $result->status);
        self::assertStringContainsString('gRPC endpoint reachable (TCP 127.0.0.1:'.$port, $result->message);
        self::assertSame($port, $result->details['port']);
    }

    public function testGrpcEndpointThatRefusesTheConnectionIsAnError(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($server, $error);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        fclose($server);

        $result = (new OtlpEndpointReachabilityCheck())->run(CheckTestHelper::context(
            ['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://127.0.0.1:'.$port, 'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc'],
            networkTimeoutSeconds: 0.5,
        ));

        self::assertSame(Status::Error, $result->status);
        self::assertStringContainsString('OTLP gRPC endpoint unreachable', $result->message);
        self::assertNotNull($result->remediation);
    }

    public function testGrpcEndpointWithoutAPortDefaultsTo4317(): void
    {
        $result = (new OtlpEndpointReachabilityCheck())->run(CheckTestHelper::context(
            ['OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://127.0.0.1', 'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc'],
            networkTimeoutSeconds: 0.5,
        ));

        self::assertSame(4317, $result->details['port']);
    }

    public function testUnparsableGrpcEndpointIsAnError(): void
    {
        $result = (new OtlpEndpointReachabilityCheck())->run(CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http:///nohost',
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc',
        ]));

        self::assertSame(Status::Error, $result->status);
        self::assertStringContainsString('Cannot parse gRPC endpoint', $result->message);
    }
}
