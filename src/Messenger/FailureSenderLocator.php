<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use Psr\Container\ContainerInterface;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * Only the worker's failure listener gets these senders. Other users of the
 * same transports, including the retry listener, keep their original services.
 *
 * @internal
 */
final class FailureSenderLocator implements ContainerInterface
{
    public function __construct(
        private readonly ContainerInterface $senders,
        private readonly WorkerMetrics $metrics,
    ) {
    }

    public function has(string $id): bool
    {
        return $this->senders->has($id);
    }

    public function get(string $id): SenderInterface
    {
        $sender = $this->senders->get($id);
        \assert($sender instanceof SenderInterface);

        return new MeteredFailureSender($sender, $this->metrics, $id);
    }
}
