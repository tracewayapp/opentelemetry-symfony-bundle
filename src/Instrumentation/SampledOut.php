<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;

/**
 * Tells that a span created now would be dropped with its parent, so that it need not be built.
 *
 * @internal
 */
final class SampledOut
{
    private static bool $isFollowed = true;

    /** The application's own sampler may record a span whose parent it dropped. */
    public static function expectOwnSampler(bool $isOwn): void
    {
        self::$isFollowed = !$isOwn;
    }

    public static function isCurrent(): bool
    {
        return self::is(Span::fromContext(Context::getCurrent()));
    }

    /** Every sampler the SDK offers follows a local parent it dropped. */
    public static function is(SpanInterface $parent): bool
    {
        if (!self::$isFollowed || $parent->isRecording()) {
            return false;
        }
        $context = $parent->getContext();

        return $context->isValid() && !$context->isSampled() && !$context->isRemote();
    }
}
