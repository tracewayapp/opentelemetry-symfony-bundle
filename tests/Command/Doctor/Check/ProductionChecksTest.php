<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Check;

use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Production\ExporterTimeoutCheck;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Production\LogCorrelationCheck;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Production\OutageProtectionCheck;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Production\RuntimeCheck;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Status;
use Traceway\OpenTelemetryBundle\Exporter\OutageAwareTransportFactory;
use Traceway\OpenTelemetryBundle\Exporter\OutageMarker;
use Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Support\CheckTestHelper;

final class ProductionChecksTest extends TestCase
{
    public function testRuntimeExplainsCliScopeAndDetectsDebugMode(): void
    {
        $check = new RuntimeCheck();
        self::assertSame(Status::Warning, $check->run(CheckTestHelper::context(params: ['kernel.debug' => true]))->status);
        self::assertSame(Status::Warning, $check->run(CheckTestHelper::context(params: ['open_telemetry.enabled' => false]))->status);
        self::assertStringContainsString('PHP-FPM', $check->run(CheckTestHelper::context())->message);
    }

    public function testTimeoutAppliesOnlyToConfiguredOtlpSignals(): void
    {
        $check = new ExporterTimeoutCheck();
        $env = [
            'OTEL_TRACES_EXPORTER' => 'console',
            'OTEL_METRICS_EXPORTER' => 'none',
            'OTEL_EXPORTER_OTLP_LOGS_TIMEOUT' => '1000',
            'OTEL_EXPORTER_OTLP_TIMEOUT' => '3000',
        ];
        $result = $check->run(CheckTestHelper::context($env));
        self::assertSame(Status::Ok, $result->status);
        self::assertSame(['logs' => 1000], $result->details['timeout_ms']);
        self::assertSame(Status::Skipped, $check->run(CheckTestHelper::context(['OTEL_LOGS_EXPORTER' => 'none'] + $env))->status);
        self::assertSame(Status::Skipped, $check->run(CheckTestHelper::context(['OTEL_SDK_DISABLED' => 'true']))->status);
        self::assertSame(Status::Error, $check->run(CheckTestHelper::context(['OTEL_EXPORTER_OTLP_TIMEOUT' => '1s']))->status);
    }

    public function testLogCorrelationChecksTheActiveProcessorAndMonologBundle(): void
    {
        $check = new LogCorrelationCheck();
        self::assertSame(Status::Skipped, $check->run(CheckTestHelper::context())->status);
        $params = ['open_telemetry.traces.enabled' => true];
        self::assertSame(Status::Warning, $check->run(CheckTestHelper::context(params: $params))->status);
        $params['open_telemetry.logs.correlation.enabled'] = true;
        self::assertSame(Status::Warning, $check->run(CheckTestHelper::context(params: $params))->status);
        $params['kernel.bundles'] = ['MonologBundle' => 'MonologBundle'];
        self::assertSame(Status::Ok, $check->run(CheckTestHelper::context(params: $params))->status);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOutageStatusReadsSharedCooldownWithoutResumingExports(): void
    {
        if (!class_exists(OtlpHttpTransportFactory::class)) {
            self::markTestSkipped('Install open-telemetry/exporter-otlp to test the transport.');
        }

        $check = new OutageProtectionCheck();
        $endpoint = 'https://collector.test:4318/v1/traces?secret=private';
        $context = CheckTestHelper::context([
            'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT' => $endpoint,
            'OTEL_EXPORTER_OTLP_METRICS_PROTOCOL' => 'grpc',
            'OTEL_LOGS_EXPORTER' => 'none',
        ]);
        self::assertSame(Status::Warning, $check->run($context)->status);
        self::assertSame(Status::Skipped, $check->run(CheckTestHelper::context(['OTEL_EXPORTER_OTLP_PROTOCOL' => 'grpc']))->status);
        $directory = sys_get_temp_dir().'/traceway-doctor-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $marker = new OutageMarker($endpoint, $directory, 30);
        try {
            OutageAwareTransportFactory::register(0, 30, $directory);
            self::assertSame(Status::Ok, $check->run($context)->status);
            $marker->activate();
            $result = $check->run($context);
            self::assertSame(Status::Warning, $result->status);
            self::assertSame(['traces'], array_keys($result->details['remaining_seconds']));
            self::assertGreaterThan(0, $result->details['remaining_seconds']['traces']);
            self::assertStringNotContainsString('private', json_encode($result, \JSON_THROW_ON_ERROR));
            self::assertTrue($marker->isActive());
        } finally {
            $marker->clear();
            rmdir($directory);
        }
    }
}
