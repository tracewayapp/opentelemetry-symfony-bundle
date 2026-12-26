<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Exporter;

use OpenTelemetry\SDK\Common\Export\TransportInterface;
use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\ErrorFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;

/**
 * Drops exports for a while after one failed to reach the collector, so an outage costs one request a timeout and not all of them.
 *
 * @template-covariant CONTENT_TYPE of string
 *
 * @implements TransportInterface<CONTENT_TYPE>
 *
 * @internal
 */
final class OutageAwareTransport implements TransportInterface
{
    /** Bad request, payload too large, unprocessable content. */
    private const PAYLOAD_REFUSED = [400, 413, 422];

    /** @param TransportInterface<CONTENT_TYPE> $transport */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly ?OutageMarker $marker,
    ) {
    }

    public function contentType(): string
    {
        return $this->transport->contentType();
    }

    /** @return FutureInterface<string|null> */
    public function send(string $payload, ?CancellationInterface $cancellation = null): FutureInterface
    {
        // Null is how a transport reports an empty reply, so exporters neither fail nor log for each dropped batch.
        if ($this->marker?->isActive()) {
            Health::record('export.suppressed');

            return new CompletedFuture(null);
        }

        try {
            $future = $this->transport->send($payload, $cancellation);
            $future->await();
            if ($this->marker?->isProbe()) {
                $this->marker->clear();
                Health::record('export.recovered');
            }
        } catch (\Throwable $e) {
            Health::record('export.failure');
            // A wrong token or path fails the next export too, so only a refusal of this one payload counts as the collector being up.
            \in_array($e->getCode(), self::PAYLOAD_REFUSED, true) ? $this->marker?->clear() : $this->marker?->activate();

            return $future ?? new ErrorFuture($e);
        }

        return $future;
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->transport->forceFlush($cancellation);
    }
}
