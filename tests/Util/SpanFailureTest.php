<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Util;

use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Tracing;

final class SpanFailureTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testInvalidUtf8DoesNotCostTheWholeExport(): void
    {
        try {
            (new Tracing('test'))->trace('work', static function (): void {
                throw new \RuntimeException("Cannot parse \"\xff\" from https://u:hunter2@example.com/");
            });
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("\xff", $e->getMessage(), 'the application still gets its own exception');
        }

        $span = $this->exporter->getSpans()[0];
        foreach ([$span->getStatus()->getDescription(), ...array_values($span->getEvents()[0]->getAttributes()->toArray())] as $text) {
            self::assertIsString($text);
            self::assertTrue(mb_check_encoding($text, 'UTF-8'), 'OTLP rejects the export otherwise');
            self::assertStringNotContainsString('hunter2', $text);
        }
        self::assertSame('Cannot parse "?" from https://REDACTED:REDACTED@example.com/', $span->getStatus()->getDescription());
    }
}
