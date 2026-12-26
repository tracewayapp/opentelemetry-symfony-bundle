<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle;

use OpenTelemetry\Context\Context;

/** Pass the returned closure to a Fiber while its parent context is still current. */
final class FiberContext
{
    /**
     * @template T
     *
     * @param callable(mixed...): T $operation
     *
     * @return \Closure(mixed...): T
     */
    public static function wrap(callable $operation): \Closure
    {
        $parent = self::isUnbound() ? Context::getRoot() : Context::getCurrent();

        return static function (mixed ...$arguments) use ($operation, $parent): mixed {
            $scope = $parent->activate();

            try {
                return $operation(...$arguments);
            } finally {
                $scope->detach();
            }
        };
    }

    /** @internal Avoid the SDK's main-thread fallback in a Fiber with no attached context. */
    public static function isUnbound(): bool
    {
        if (null === \Fiber::getCurrent()) {
            return false;
        }

        // With automatic forking, an inherited context has no local scope either.
        // Only the SDK fallback to the main thread raises a warning on this read.
        $unbound = false;
        set_error_handler(static function () use (&$unbound): bool {
            $unbound = true;

            return true;
        }, \E_USER_WARNING);
        try {
            Context::storage()->scope();
        } finally {
            restore_error_handler();
        }

        return $unbound;
    }
}
