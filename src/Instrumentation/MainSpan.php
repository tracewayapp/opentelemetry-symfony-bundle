<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;

/**
 * Finds the span of the current unit of work (request, command, message, scheduled task) from anywhere below it.
 *
 * @internal
 */
final class MainSpan
{
    /** @var ContextKeyInterface<SpanInterface>|null Context lookups compare key identity, so the instance must be reused. */
    private static ?ContextKeyInterface $key = null;

    /** The context to run under a new span, which is the main one unless it is already inside another unit of work. */
    public static function contextFor(SpanInterface $span): ContextInterface
    {
        $context = $span->storeInContext(Context::getCurrent());

        return null === $context->get(self::key()) ? self::storeIn($context, $span) : $context;
    }

    public static function storeIn(ContextInterface $context, SpanInterface $span): ContextInterface
    {
        return $context->with(self::key(), $span);
    }

    public static function fromContext(ContextInterface $context): ?SpanInterface
    {
        return null === self::$key ? null : $context->get(self::$key);
    }

    public static function current(): ?SpanInterface
    {
        return null === self::$key ? null : Context::getCurrent()->get(self::$key);
    }

    /** @return ContextKeyInterface<SpanInterface> */
    private static function key(): ContextKeyInterface
    {
        return self::$key ??= Context::createKey(self::class);
    }
}
