<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Util;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Twig\TraceExtension;
use Traceway\OpenTelemetryBundle\Util\CurrentTrace;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class CurrentTraceTest extends TestCase
{
    private const TEMPLATE = '{{ trace_id() }}|{{ trace_url() }}|{{ trace_meta() }}';

    public function testTemplatesCanNameTheTrace(): void
    {
        [$trace, $span] = [str_repeat('a', 32), str_repeat('b', 16)];

        self::assertSame("$trace|https://traces.test/$trace|<meta name=\"traceparent\" content=\"00-$trace-$span-01\">", $this->render(TraceFlags::SAMPLED));
        self::assertStringStartsWith("$trace||<meta", $this->render(TraceFlags::DEFAULT), 'no link to a trace the backend does not have');
    }

    public function testNothingOutsideATrace(): void
    {
        self::assertSame('||', $this->render(null));
    }

    private function render(?int $flags): string
    {
        $twig = new Environment(new ArrayLoader(['t' => self::TEMPLATE]));
        $twig->addExtension(new TraceExtension(new CurrentTrace('https://traces.test/{traceId}')));
        $scope = null === $flags ? null : Span::wrap(SpanContext::create(str_repeat('a', 32), str_repeat('b', 16), $flags))->activate();

        try {
            return $twig->render('t');
        } finally {
            $scope?->detach();
        }
    }
}
