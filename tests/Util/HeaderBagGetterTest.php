<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Util;

use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;
use Traceway\OpenTelemetryBundle\Util\HeaderBagGetter;

final class HeaderBagGetterTest extends TestCase
{
    public function testExtractionPreservesMixedCaseAndRepeatedHeaders(): void
    {
        $headers = new HeaderBag([
            'TraceParent' => '00-0123456789abcdef0123456789abcdef-1234567890abcdef-01',
            'Baggage' => ['first=1', 'second=2'],
        ]);
        $getter = new HeaderBagGetter();
        $parent = TraceContextPropagator::getInstance()->extract($headers, $getter);
        self::assertSame('1234567890abcdef', Span::fromContext($parent)->getContext()->getSpanId());
        self::assertSame(['traceparent', 'baggage'], $getter->keys($headers));
        self::assertSame('first=1', $getter->get($headers, 'baggage'));
        self::assertSame(['first=1', 'second=2'], $getter->getAll($headers, 'BAGGAGE'));
        self::assertSame([], $getter->getAll($headers, 'missing'));
    }
}
