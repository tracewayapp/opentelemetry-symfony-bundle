<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Util;

use Monolog\Level;
use Monolog\LogRecord;
use OpenTelemetry\API\Globals;
use OpenTelemetry\Contrib\Otlp\LogsConverter;
use OpenTelemetry\Contrib\Otlp\SpanConverter;
use OpenTelemetry\SDK\Logs\ReadableLogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\StackMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Traceway\OpenTelemetryBundle\Ai\GenAi;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbSpanBuilder;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanAttributeProviderInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanCustomization;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanNameResolverInterface;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\TraceStamp;
use Traceway\OpenTelemetryBundle\Monolog\OtelLogHandler;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Tracing;
use Traceway\OpenTelemetryBundle\Util\UrlSanitizer;
use Traceway\OpenTelemetryBundle\Util\Utf8;

final class Utf8Test extends TestCase
{
    use OTelTestTrait;

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    #[DataProvider('cuts')]
    public function testCutKeepsWholeCharacters(string $text, int $maxBytes, string $expected): void
    {
        self::assertSame($expected, Utf8::cut($text, $maxBytes));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function cuts(): iterable
    {
        yield 'shorter than the limit' => ['café', 10, 'café'];
        yield 'exactly the limit' => ['café', 5, 'café'];
        yield 'inside two bytes' => ['café', 4, 'caf'];
        yield 'inside three bytes' => ['a€', 3, 'a'];
        yield 'after three bytes' => ['a€b', 4, 'a€'];
        yield 'inside four bytes' => ['a😀', 4, 'a'];
        yield 'nothing left' => ['€', 1, ''];
        yield 'nothing wanted' => ['abc', 0, ''];
    }

    #[RequiresPhpExtension('mbstring')]
    public function testCutAgreesWithMbStrcut(): void
    {
        $text = str_repeat('aé€😀', 5);
        for ($length = 0; $length <= \strlen($text) + 1; ++$length) {
            self::assertSame(mb_strcut($text, 0, $length, 'UTF-8'), Utf8::cut($text, $length));
        }
    }

    public function testUrlsAreText(): void
    {
        self::assertSame(mb_scrub("https://example.com/caf\xe9", 'UTF-8'), UrlSanitizer::sanitizeUrl("https://example.com/caf\xe9"));
    }

    public function testNoSpanNameCostsTheWholeExport(): void
    {
        $this->setUpOTel();
        $tracer = Globals::tracerProvider()->getTracer('test');

        DbSpanBuilder::startSpan($tracer, "SELECT 1 FROM caf\xe9", true, 'mysql', 'shop', null, null)->end();
        (new Tracing('test'))->trace("caf\xe9", static fn (): int => 1);
        (new OpenTelemetryMiddleware('test'))->handle(new Envelope(new \stdClass(), [new ReceivedStamp('async'), new TraceStamp("caf\xe9")]), new StackMiddleware());
        $resolver = $this->createStub(SpanNameResolverInterface::class);
        $resolver->method('resolve')->willReturn("caf\xe9");
        $span = $tracer->spanBuilder('GET')->startSpan();
        (new SpanCustomization([], [$resolver]))->apply($span, Request::create('/'), 'GET');
        $span->end();
        $tracer->spanBuilder('chat '.GenAi::modelName("caf\xe9"))->startSpan()->end();

        $spans = $this->exporter->getSpans();
        self::assertCount(5, $spans);
        self::assertStringNotContainsString('bytes_value', (new SpanConverter())->convert($spans)->serializeToJsonString());
        self::assertSame('SELECT caf?', $spans[0]->getName());
        self::assertSame('SELECT 1 FROM caf?', $spans[0]->getAttributes()->get('db.query.text'));
    }

    public function testNoAttributeKeyCostsTheWholeExport(): void
    {
        $this->setUpOTel();
        $tracer = Globals::tracerProvider()->getTracer('test');

        (new Tracing('test'))->trace('import', static fn (): int => 1, ["caf\xe9" => "th\xe9", '' => 'dropped', 'rows' => 3]);
        $provider = $this->createStub(SpanAttributeProviderInterface::class);
        $provider->method('attributes')->willReturn(["caf\xe9" => "th\xe9", '' => 'dropped', 'rows' => 3]);
        $span = $tracer->spanBuilder('GET')->startSpan();
        (new SpanCustomization([$provider], []))->apply($span, Request::create('/'), 'GET');
        $span->end();

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertSame(['caf?' => 'th?', 'rows' => 3], $spans[0]->getAttributes()->toArray());
        self::assertSame(['caf?' => 'th?', 'rows' => 3], $spans[1]->getAttributes()->toArray());
        self::assertStringNotContainsString('bytes_value', (new SpanConverter())->convert($spans)->serializeToJsonString());
    }

    public function testNoLogContextKeyCostsTheWholeExport(): void
    {
        $this->setUpOTel();

        (new OtelLogHandler(unprefixedAttributes: true))->handle(new LogRecord(new \DateTimeImmutable(), 'app', Level::Warning, 'Form rejected', ["caf\xe9" => 'x', '' => 'y', 'name' => 'z'], ["\xff" => 1]));

        /** @var list<ReadableLogRecord> $records */
        $records = $this->logExporter->getStorage()->getArrayCopy();
        self::assertSame(['caf?' => 'x', 'name' => 'z', '?' => 1], $records[0]->getAttributes()->toArray());
        self::assertSame(1, (new LogsConverter())->convert($records)->getResourceLogs()->count());
    }
}
