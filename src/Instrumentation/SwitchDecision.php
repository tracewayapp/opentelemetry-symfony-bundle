<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextKeyInterface;

/** @internal A switch can itself consult a cache or database. Suppress recursion in this context only. */
final class SwitchDecision
{
    /** @var ContextKeyInterface<bool> */
    private static ContextKeyInterface $checking;

    public static function allows(InstrumentationSwitchInterface $switch, string $integration, string $operation): bool
    {
        $context = Context::getCurrent();
        $checking = self::$checking ??= Context::createKey(self::class);
        if ($context->get($checking)) {
            return false;
        }

        $scope = $context->with($checking, true)->activate();
        try {
            return $switch->isActive($integration, $operation);
        } catch (\Throwable) {
            Health::record('instrumentation.switch.failure');

            return false;
        } finally {
            $scope->detach();
        }
    }
}
