<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;

/**
 * Tells that a span created now would be dropped with its parent, so that it need not be built.
 *
 * @internal
 */
final class SampledOut
{
    private static bool $isFollowed = true;

    /** @var \WeakReference<ContextInterface>|null */
    private static ?\WeakReference $lastDrop = null;

    /** The application's own sampler may record a span whose parent it dropped. */
    public static function expectOwnSampler(bool $isOwn): void
    {
        self::$isFollowed = !$isOwn;
        self::$lastDrop = null;
    }

    public static function isCurrent(): bool
    {
        return self::skipChild(Context::getCurrent());
    }

    /** OpenTelemetry contexts are immutable. Remember only the last local drop, without pinning it in a worker. */
    public static function skipChild(ContextInterface $context, bool $onlyWithParent = false): bool
    {
        if (self::$lastDrop?->get() === $context) {
            return true;
        }

        $parent = Span::fromContext($context);
        if (self::is($parent)) {
            self::$lastDrop = \WeakReference::create($context);

            return true;
        }

        return $onlyWithParent && (!$parent->getContext()->isValid() || LongRunningCommandSpan::isCurrent($context));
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
