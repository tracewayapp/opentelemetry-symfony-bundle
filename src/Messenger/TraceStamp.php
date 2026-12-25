<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Overrides, for one message, how the worker that handles it traces it.
 */
final class TraceStamp implements StampInterface
{
    /** The worker's span continues the trace the message was dispatched in. */
    public const CONTINUE = 'continue';
    /** The worker's span starts a trace of its own and links to the one the message was dispatched in. */
    public const LINK = 'link';

    /**
     * @param string|null $name     what stands in for the message class in the span name
     * @param string|null $strategy TraceStamp::CONTINUE or TraceStamp::LINK; null follows traces.messenger.root_spans
     */
    public function __construct(
        private readonly ?string $name = null,
        private readonly ?string $strategy = null,
    ) {
        if (null !== $strategy && !\in_array($strategy, [self::CONTINUE, self::LINK], true)) {
            throw new \InvalidArgumentException(\sprintf('Unknown trace strategy "%s": use TraceStamp::CONTINUE or TraceStamp::LINK.', $strategy));
        }
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function getStrategy(): ?string
    {
        return $this->strategy;
    }
}
