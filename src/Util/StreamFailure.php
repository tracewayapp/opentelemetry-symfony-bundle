<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** @internal Symfony can still replace a failed stream before PHP commits its headers. */
final class StreamFailure
{
    public static function statusCode(\Throwable $error, bool $headersSent): ?int
    {
        if ($headersSent) {
            return null;
        }

        return $error instanceof HttpExceptionInterface ? $error->getStatusCode() : Response::HTTP_INTERNAL_SERVER_ERROR;
    }
}
