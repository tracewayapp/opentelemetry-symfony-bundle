<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\Context\Context;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Traceway\OpenTelemetryBundle\FiberContext;

/** @internal Keep the message policy local to the handling context, including nested dispatch. */
final class ContentMiddleware implements MiddlewareInterface
{
    /**
     * @param list<string> $messages
     * @param list<string> $included
     */
    public function __construct(
        private readonly array $messages,
        private readonly array $included = [],
        private readonly bool $selective = false,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (FiberContext::isUnbound()) {
            return $stack->next()->handle($envelope, $stack);
        }

        $message = $envelope->getMessage();
        if (OperationPattern::matches($message, $this->messages)) {
            $context = ContentPolicy::block(Context::getCurrent());
        } elseif ($this->selective || [] !== $this->included) {
            $context = ContentPolicy::forMessage(Context::getCurrent(), OperationPattern::matches($message, $this->included));
        } else {
            return $stack->next()->handle($envelope, $stack);
        }

        $scope = $context->activate();
        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            $scope->detach();
        }
    }
}
