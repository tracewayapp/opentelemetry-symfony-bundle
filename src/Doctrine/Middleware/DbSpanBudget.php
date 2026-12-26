<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use OpenTelemetry\API\Trace\LocalRootSpan;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\Context\Context;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;

/** @internal */
final class DbSpanBudget
{
    public const DROPPED_ATTRIBUTE = 'traceway.db.spans_dropped';

    /** @var \WeakMap<SpanInterface, int> Shared by all connections and children of a local main span. */
    private readonly \WeakMap $counts;

    private int $dropped = 0;

    public function __construct(
        private readonly int $maxSpansPerTrace,
    ) {
        $this->counts = new \WeakMap();
    }

    public function isEnabled(): bool
    {
        return $this->maxSpansPerTrace > 0;
    }

    public function tryAcquire(): bool
    {
        if (!$this->isEnabled()) {
            return true;
        }

        $context = Context::getCurrent();
        $parent = Span::fromContext($context);
        $parentContext = $parent->getContext();

        if (!$parentContext->isValid()) {
            return true;
        }

        // Prefer the request or message over a long-lived worker. For manually
        // instrumented code the SDK keeps the local root across nested scopes.
        $owner = MainSpan::fromContext($context) ?? LocalRootSpan::fromContext($context);
        if ($owner->getContext()->getTraceId() !== $parentContext->getTraceId()) {
            $owner = $parent;
        }

        $attempts = ($this->counts[$owner] ?? 0) + 1;
        $this->counts[$owner] = $attempts;
        $this->dropped = max(0, $attempts - $this->maxSpansPerTrace);
        if (0 === $this->dropped) {
            return true;
        }

        Health::record('db.limit');
        $parent->setAttribute(self::DROPPED_ATTRIBUTE, $this->dropped);

        return false;
    }

    public function dropped(): int
    {
        return $this->dropped;
    }
}
