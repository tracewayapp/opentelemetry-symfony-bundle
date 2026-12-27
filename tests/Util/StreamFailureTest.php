<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Util;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Traceway\OpenTelemetryBundle\Util\StreamFailure;

final class StreamFailureTest extends TestCase
{
    public function testOnlyUncommittedHeadersCanBeReplaced(): void
    {
        $error = new AccessDeniedHttpException();
        self::assertSame(403, StreamFailure::statusCode($error, false));
        self::assertSame(500, StreamFailure::statusCode(new \RuntimeException(), false));
        self::assertNull(StreamFailure::statusCode($error, true));
    }
}
