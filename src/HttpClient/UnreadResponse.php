<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\HttpClient;

use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Waits for a response nobody read, and throws when it failed, as Symfony is about to do in the destructor.
 *
 * @internal
 */
final class UnreadResponse
{
    public static function settle(ResponseInterface $response): void
    {
        if (method_exists($response, 'doDestruct')) {
            // Not the destructor itself, which also counts the live responses and must therefore run once.
            (function (): void { $this->doDestruct(); })->call($response);
        } elseif (method_exists($response, '__destruct')) {
            $response->__destruct();
        }
    }
}
