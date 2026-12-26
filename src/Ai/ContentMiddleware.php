<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\Context\Context;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/** @internal Keep the exclusion local to the handling context, including nested dispatch. */
final class ContentMiddleware implements MiddlewareInterface
{
    /** @param list<string> $messages */
    public function __construct(private readonly array $messages)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        foreach ($this->messages as $type) {
            if ($envelope->getMessage() instanceof $type) {
                $scope = ContentPolicy::block(Context::getCurrent())->activate();
                try {
                    return $stack->next()->handle($envelope, $stack);
                } finally {
                    $scope->detach();
                }
            }
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
