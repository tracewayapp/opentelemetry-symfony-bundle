<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

use OpenTelemetry\API\Trace\Span;

/**
 * The trace the application is in right now.
 */
final class CurrentTrace
{
    /**
     * @param string|null $urlTemplate where the backend shows a trace, with "{traceId}" in place of its id
     */
    public function __construct(
        private readonly ?string $urlTemplate = null,
    ) {
    }

    public function id(): ?string
    {
        $context = Span::getCurrent()->getContext();

        return $context->isValid() ? $context->getTraceId() : null;
    }

    /** Null as well when the trace is not sampled, since the backend will not have it. */
    public function url(): ?string
    {
        $context = Span::getCurrent()->getContext();

        return null !== $this->urlTemplate && $context->isValid() && $context->isSampled() ? str_replace('{traceId}', $context->getTraceId(), $this->urlTemplate) : null;
    }

    /** What OpenTelemetry's document-load instrumentation for browsers reads. */
    public function metaTag(): string
    {
        $context = Span::getCurrent()->getContext();

        return $context->isValid() ? \sprintf('<meta name="traceparent" content="00-%s-%s-%02x">', $context->getTraceId(), $context->getSpanId(), $context->getTraceFlags()) : '';
    }
}
