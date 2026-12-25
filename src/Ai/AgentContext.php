<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\Context\ContextInterface;

/**
 * The context of the running agent, for tools that symfony/ai runs in Fibers: OpenTelemetry's own does not follow there.
 *
 * @internal
 */
final class AgentContext
{
    private static ?ContextInterface $current = null;

    public static function current(): ?ContextInterface
    {
        return self::$current;
    }

    /** @return ContextInterface|null what to hand to leave() */
    public static function enter(ContextInterface $context): ?ContextInterface
    {
        [$outer, self::$current] = [self::$current, $context];

        return $outer;
    }

    public static function leave(?ContextInterface $outer): void
    {
        self::$current = $outer;
    }
}
