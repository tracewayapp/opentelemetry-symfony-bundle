<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use Traceway\OpenTelemetryBundle\FiberContext;

/** @internal Event listeners never create a root span or retain event objects. */
final class IntegrationEvent
{
    public static function target(): ?SpanInterface
    {
        if (FiberContext::isUnbound()) {
            return null;
        }

        $context = Context::getCurrent();
        if (LongRunningCommandSpan::isCurrent($context)) {
            return null;
        }

        $span = Span::fromContext($context);

        return $span->isRecording() ? $span : null;
    }

    /** Accept ordinary configuration identifiers, excluding paths, values and generated anonymous class names. */
    public static function identifier(?string $value): ?string
    {
        return null !== $value && preg_match('/\A[a-zA-Z_][a-zA-Z0-9_.:-]{0,95}\z/', $value) ? $value : null;
    }
}
