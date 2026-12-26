<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Util;

use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\Severity;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Monolog\OtelLogHandler;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Util\CapturedHeaders;
use Traceway\OpenTelemetryBundle\Util\Redaction;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;
use Traceway\OpenTelemetryBundle\Util\UrlSanitizer;

final class PrivacyTest extends TestCase
{
    use OTelTestTrait;

    private const ENV = 'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN';

    private ?string $old = null;

    protected function setUp(): void
    {
        $this->old = $_SERVER[self::ENV] ?? null;
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        if (null === $this->old) {
            unset($_SERVER[self::ENV]);
        } else {
            $_SERVER[self::ENV] = $this->old;
        }
        Redaction::configure([]);
        $this->tearDownOTel();
    }

    public function testOneListProtectsHeadersQueryAndSqlEvenWithLiteralSanitizationOff(): void
    {
        Redaction::configure(['x-id', 'db.query.text']);
        $headers = CapturedHeaders::attributes(CapturedHeaders::REQUEST, ['X-ID', 'Cookie'], static fn () => ['private']);
        self::assertSame(['REDACTED'], $headers['http.request.header.x-id']);
        self::assertSame(['REDACTED'], $headers['http.request.header.cookie']);
        self::assertSame('X%2Did[]=REDACTED&foo=yes&token=REDACTED', UrlSanitizer::sanitizeQuery('X%2Did[]=private&foo=yes&token=private'));
        self::assertSame('data%5Btoken%5D=REDACTED', UrlSanitizer::sanitizeQuery('data%5Btoken%5D=private'));
        self::assertSame('REDACTED', Redaction::sql("SELECT 'private'", 'mysql', false));
        Redaction::configure([]);
        self::assertSame('X-id=1&token=REDACTED', UrlSanitizer::sanitizeQuery('X-id=1&token=2'));
    }

    public function testMasksPlaceholdersAndNestedMonologDataWithoutChangingTheRecord(): void
    {
        if (!class_exists(LogRecord::class)) {
            self::markTestSkipped('Monolog is unavailable.');
        }
        Redaction::configure(['account', 'monolog.context.private', 'exception.message']);
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Warning, '{account} {private} {exception}', [
            'account' => 'raw',
            'private' => 'secret',
            'payload' => ['API_KEY' => 'private', 'Account' => 'raw', 'page' => 1],
            'exception' => new \RuntimeException('message'),
            'previous' => [new \RuntimeException('private nested text')],
        ], ['url' => 'https://host/?token=private']);
        (new OtelLogHandler())->handle($record);
        $log = $this->logExporter->getStorage()[0];
        self::assertSame('REDACTED REDACTED REDACTED', $log->getBody());
        $attributes = $log->getAttributes()->toArray();
        self::assertSame('REDACTED', $attributes['monolog.context.account']);
        self::assertSame('REDACTED', $attributes['monolog.context.private']);
        self::assertSame('{"API_KEY":"REDACTED","Account":"REDACTED","page":1}', $attributes['monolog.context.payload']);
        self::assertSame('https://host/?token=REDACTED', $attributes['monolog.extra.url']);
        self::assertSame('REDACTED', $attributes['exception.stacktrace']);
        self::assertStringNotContainsString('private nested text', $attributes['monolog.context.previous']);
        self::assertSame('raw', $record->context['account']);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function modes(): iterable
    {
        yield 'default' => ['', 1, 0];
        yield 'unknown' => ['invalid', 1, 0];
        yield 'log only' => ['logs', 0, 1];
        yield 'migration' => ['logs/dup', 1, 1];
    }

    #[DataProvider('modes')]
    public function testExceptionSignalHonorsOriginatingSpanAndProtectsStatusAndStack(string $mode, int $events, int $logs): void
    {
        $_SERVER[self::ENV] = $mode;
        Redaction::configure(['exception.message']);
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('client')->setSpanKind(SpanKind::KIND_CLIENT)->startSpan();
        $error = new \RuntimeException('sensitive', previous: new \Exception('secret'));
        $weak = \WeakReference::create($error);
        SpanFailure::record($span, $error);
        $span->end();
        unset($error);
        self::assertNull($weak->get());
        $data = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_ERROR, $data->getStatus()->getCode());
        self::assertSame('REDACTED', $data->getStatus()->getDescription());
        self::assertCount($events, $data->getEvents());
        self::assertCount($logs, $this->logExporter->getStorage());
        foreach ($this->logExporter->getStorage() as $log) {
            self::assertSame('exception', $log->getEventName());
            self::assertSame(Severity::WARN->value, $log->getSeverityNumber());
            self::assertSame($span->getContext()->getSpanId(), $log->getSpanContext()?->getSpanId());
        }
        foreach ([...$data->getEvents(), ...$this->logExporter->getStorage()] as $signal) {
            self::assertSame(\RuntimeException::class, $signal->getAttributes()->get('exception.type'));
            self::assertSame('REDACTED', $signal->getAttributes()->get('exception.message'));
            self::assertSame('REDACTED', $signal->getAttributes()->get('exception.stacktrace'));
        }
    }

    public function testMonologAndInstrumentationShareOneExceptionPerTraceInEitherOrder(): void
    {
        if (!class_exists(LogRecord::class)) {
            self::markTestSkipped('Monolog is unavailable.');
        }
        $_SERVER[self::ENV] = 'logs';
        $exception = new \RuntimeException('failure');
        $handler = new OtelLogHandler();
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, 'user message', ['exception' => $exception]);
        foreach ([true, false] as $first) {
            $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('run')->startSpan();
            $scope = $span->activate();
            try {
                if ($first) {
                    $handler->handle($record);
                }
                SpanFailure::record($span, $exception);
                if (!$first) {
                    $handler->handle($record);
                }
            } finally {
                $scope->detach();
                $span->end();
            }

            $logs = $this->logExporter->getStorage()->exchangeArray([]);
            self::assertCount(1, array_filter($logs, static fn (ReadableLogRecord $log): bool => 'exception' === $log->getEventName()));
            self::assertCount(1, array_filter($logs, static fn (ReadableLogRecord $log): bool => null !== $log->getAttributes()->get('exception.type')));
            self::assertCount(1, array_filter($logs, static fn (ReadableLogRecord $log): bool => 'user message' === $log->getBody()));
        }
    }
}
