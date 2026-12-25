<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\HttpClient;

use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Contracts\HttpClient\ChunkInterface;

/**
 * Looks at a chunk without the application noticing.
 *
 * @internal
 */
final class StreamedChunk
{
    /**
     * Tells the end of the response from an idle timeout, which is not a failure: the stream goes on.
     *
     * @throws \Throwable when the transport failed
     */
    public static function isLast(ChunkInterface $chunk): bool
    {
        try {
            return !$chunk->isTimeout() && $chunk->isLast();
        } finally {
            // An error chunk throws on destruction unless it was inspected, and only the application's own look at it counts.
            if ($chunk instanceof ErrorChunk) {
                $chunk->didThrow(false);
            }
        }
    }
}
