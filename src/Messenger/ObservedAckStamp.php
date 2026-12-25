<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\AckStamp;

/**
 * Tells an observer how a batch handler settled its message, leaving everything else about the stamp as it was.
 *
 * @internal
 */
final class ObservedAckStamp
{
    /**
     * @param \Closure(\Throwable|null): void $observer
     */
    public static function replaceIn(Envelope $envelope, \Closure $observer): Envelope
    {
        $stamp = $envelope->last(AckStamp::class);
        if (!$stamp instanceof AckStamp) {
            return $envelope;
        }

        $ack = static function (Envelope $acked, ?\Throwable $e = null) use ($stamp, $observer): void {
            $observer($e);
            $stamp->ack($acked, $e);
        };

        // Since Symfony 8.2 there is a second closure, which flushes a full batch in a dispatch of its own.
        $closures = array_values((array) $stamp);
        $closures[0] = $ack;

        return $envelope->withoutAll(AckStamp::class)->with(new AckStamp(...$closures));
    }
}
