<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Check\Runtime;

use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Runtime\ProtobufExtensionCheck;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Status;
use Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Support\CheckTestHelper;

final class ProtobufExtensionCheckTest extends TestCase
{
    public function testHttpJsonGainsFromTheExtensionToo(): void
    {
        $result = (new ProtobufExtensionCheck())->run(
            CheckTestHelper::context(['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json']),
        );

        // The SDK serializes http/json through the protobuf library too.
        self::assertSame(\extension_loaded('protobuf') ? Status::Ok : Status::Info, $result->status);
        self::assertStringContainsString('http/json', $result->message);
    }

    public function testStatusReflectsExtensionPresenceForProtobufProtocol(): void
    {
        $result = (new ProtobufExtensionCheck())->run(
            CheckTestHelper::context(['OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/protobuf']),
        );

        if (\extension_loaded('protobuf')) {
            self::assertSame(Status::Ok, $result->status);
        } else {
            self::assertSame(Status::Warning, $result->status);
            self::assertNotNull($result->remediation);
        }
    }

    public function testDefaultsToHttpProtobufWhenUnset(): void
    {
        $result = (new ProtobufExtensionCheck())->run(CheckTestHelper::context([]));

        self::assertNotSame(Status::Skipped, $result->status);
    }

    public function testSignalSpecificProtocolOverridesGeneric(): void
    {
        $result = (new ProtobufExtensionCheck())->run(CheckTestHelper::context([
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/protobuf',
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'http/json',
        ]));

        self::assertNotSame(Status::Warning, $result->status, 'http/json is the right protocol without the extension.');
        self::assertStringContainsString('http/json', $result->message);
    }

    public function testSkippedWhenAllExportersAreDisabled(): void
    {
        $result = (new ProtobufExtensionCheck())->run(CheckTestHelper::context([
            'OTEL_TRACES_EXPORTER' => 'none',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]));

        self::assertSame(Status::Skipped, $result->status);
    }

    public function testTraceOverrideDoesNotChangeTheDefaultMetricsAndLogsProtocols(): void
    {
        $result = (new ProtobufExtensionCheck())->run(CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_TRACES_PROTOCOL' => 'http/json',
        ]));

        self::assertSame(\extension_loaded('protobuf') ? Status::Ok : Status::Warning, $result->status);
        self::assertSame(['traces' => 'http/json', 'metrics' => 'http/protobuf', 'logs' => 'http/protobuf'], $result->details['protocols']);
    }

    public function testOnlyTheLogExporterUsesOtlp(): void
    {
        $result = (new ProtobufExtensionCheck())->run(CheckTestHelper::context([
            'OTEL_TRACES_EXPORTER' => 'console',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_LOGS_EXPORTER' => 'otlp',
            'OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc',
            'OTEL_EXPORTER_OTLP_LOGS_PROTOCOL' => 'HTTP/JSON',
        ]));

        self::assertSame(\extension_loaded('protobuf') ? Status::Ok : Status::Info, $result->status);
        self::assertSame(['logs' => 'http/json'], $result->details['protocols']);
    }
}
