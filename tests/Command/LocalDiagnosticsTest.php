<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;
use Traceway\OpenTelemetryBundle\Command\BenchmarkCommand;
use Traceway\OpenTelemetryBundle\Command\DebugTraceCommand;
use Traceway\OpenTelemetryBundle\Command\SetupCommand;
use Traceway\OpenTelemetryBundle\Command\Support\LocalTracing;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class LocalDiagnosticsTest extends TestCase
{
    use OTelTestTrait;

    public function testInteractiveSetupProducesAnOfflinePreview(): void
    {
        $tester = new CommandTester(new SetupCommand());
        $tester->setInputs(['collector', 'checkout-api', 'all']);
        self::assertSame(0, $tester->execute([], ['interactive' => true]));
        $text = $tester->getDisplay();
        self::assertStringContainsString('No files were written', $text);
        self::assertStringContainsString('OTEL_SERVICE_NAME=checkout-api', $text);
        self::assertStringContainsString('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318', $text);
        self::assertStringContainsString('OTEL_METRICS_EXPORTER=otlp', $text);
        self::assertStringContainsString('symfony/monolog-bundle', $text);
    }

    public function testSetupDoesNotPromptForJsonAndNeverCopiesApplicationCredentials(): void
    {
        $old = $_SERVER;
        $_SERVER['OTEL_EXPORTER_OTLP_ENDPOINT'] = 'https://private@private.test/private';
        $_SERVER['OTEL_EXPORTER_OTLP_HEADERS'] = 'Authorization=private';
        $_SERVER['OTEL_SERVICE_NAME'] = 'private';
        try {
            foreach (['collector', 'grafana-cloud', 'elastic', 'honeycomb', 'new-relic', 'datadog', 'jaeger', 'tempo'] as $backend) {
                $tester = new CommandTester(new SetupCommand());
                self::assertSame(0, $tester->execute(['--format' => 'json', '--backend' => $backend], ['interactive' => true, 'decorated' => true]));
                self::assertStringNotContainsString('private', $tester->getDisplay());
                $details = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR)['details'];
                self::assertSame($backend, $details['backend']);
                self::assertStringContainsString('OTEL_SERVICE_NAME=app', $details['environment']);
                self::assertStringContainsString('OTEL_LOGS_EXPORTER=none', $details['environment']);
                self::assertStringNotContainsString('OTEL_EXPORTER_OTLP_HEADERS=', $details['environment']);
                self::assertTrue(Yaml::parse($details['configuration'])['open_telemetry']['traces']['enabled']);
            }
        } finally {
            $_SERVER = $old;
        }
    }

    public function testInvalidSetupValuesCannotInjectEnvironmentOrConsoleMarkup(): void
    {
        $tester = new CommandTester(new SetupCommand());
        foreach ([
            ['--service' => "app\nOTEL_EXPORTER_OTLP_HEADERS=private"],
            ['--service' => '<error>private</error>'],
            ['--backend' => 'https://private.invalid'],
            ['--backend' => 'jaeger', '--signals' => 'all'],
            ['--signals' => 'private'],
        ] as $input) {
            self::assertSame(2, $tester->execute($input + ['--format' => 'json']));
            self::assertStringNotContainsString('private', $tester->getDisplay());
        }
    }

    public function testLocalTraceAndBenchmarkAreIsolatedFromActiveApplicationProviders(): void
    {
        $this->setUpOTel();
        $provider = Globals::tracerProvider();
        $parent = $provider->getTracer('application')->spanBuilder('ambient')->startSpan();
        $scope = $parent->activate();
        $context = Context::getCurrent();
        $old = $_SERVER;
        $_SERVER['OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN'] = 'logs/dup';

        try {
            foreach ([false, true] as $error) {
                $tester = new CommandTester(new DebugTraceCommand());
                self::assertSame(0, $tester->execute(['--format' => 'json', '--error' => $error]));
                $report = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR)['details'];
                self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $report['trace_id']);
                self::assertNotSame($parent->getContext()->getTraceId(), $report['trace_id']);
                self::assertSame($report['root.span_id'], $report['child.parent_span_id']);
                self::assertNotSame($report['root.span_id'], $report['child.span_id']);
                self::assertSame(StatusCode::STATUS_UNSET, $report['root.status']);
                self::assertSame($error ? StatusCode::STATUS_ERROR : StatusCode::STATUS_UNSET, $report['child.status']);
                self::assertSame($context, Context::getCurrent());
            }

            $tester = new CommandTester(new BenchmarkCommand());
            self::assertSame(0, $tester->execute(['--iterations' => '25', '--format' => 'json']));
            $report = json_decode($tester->getDisplay(), true, 16, \JSON_THROW_ON_ERROR)['details'];
            self::assertSame(25, $report['iterations']);
            self::assertGreaterThan(0, $report['traced_ns_per_call']);
            self::assertIsInt($report['retained_bytes_delta']);
            self::assertSame($provider, Globals::tracerProvider());
            self::assertSame($parent, Span::getCurrent());
            self::assertSame($context, Context::getCurrent());
            self::assertSame([], $this->exporter->getSpans());
            self::assertCount(0, $this->logExporter->getStorage());
        } finally {
            $_SERVER = $old;
            $scope->detach();
            $parent->end();
            $this->tearDownOTel();
        }
    }

    public function testLocalProviderIsDetachedAfterAnUnexpectedException(): void
    {
        $context = Context::getCurrent();
        try {
            LocalTracing::run(static function (): never {
                throw new \RuntimeException('fixture');
            });
        } catch (\RuntimeException $exception) {
            self::assertSame('fixture', $exception->getMessage());
        }
        self::assertSame($context, Context::getCurrent());
    }

    public function testBenchmarkRejectsUnboundedOrFractionalRuns(): void
    {
        $tester = new CommandTester(new BenchmarkCommand());
        foreach (['0', '-1', '1.5', '100001', '1e9', 'invalid'] as $iterations) {
            self::assertSame(2, $tester->execute(['--iterations' => $iterations]));
        }
    }
}
