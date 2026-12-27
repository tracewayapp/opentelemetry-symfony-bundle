<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;

/**
 * A synchronous child operation whose arguments and exception text can identify a person.
 *
 * @internal
 */
final class InternalOperation
{
    use TracerAwareTrait;

    public function __construct(private readonly string $tracerName)
    {
    }

    public function reset(): void
    {
        $this->resetTracer();
    }

    /**
     * @template T
     *
     * @param non-empty-string                                      $name
     * @param \Closure(): T                                         $operation
     * @param array<non-empty-string, int>                          $attributes
     * @param (\Closure(T): array<non-empty-string, bool|int>)|null $resultAttributes
     *
     * @return T
     */
    public function run(string $name, \Closure $operation, array $attributes = [], ?\Closure $resultAttributes = null): mixed
    {
        $open = $this->start($name, $attributes);
        if (null === $open) {
            return $operation();
        }

        try {
            $result = $operation();
            if (null !== $resultAttributes) {
                try {
                    if ($open->span->isRecording()) {
                        $open->span->setAttributes($resultAttributes($result));
                    }
                } catch (\Throwable) {
                    Health::record('instrumentation.attributes.failure');
                }
            }

            return $result;
        } catch (\Throwable $failure) {
            try {
                $open->span->setAttribute(ErrorAttributes::ERROR_TYPE, ErrorTypeResolver::resolve($failure))
                    ->setStatus(StatusCode::STATUS_ERROR);
            } catch (\Throwable) {
                Health::record('instrumentation.attributes.failure');
            }

            throw $failure;
        } finally {
            try {
                $open->end();
            } catch (\Throwable) {
                Health::record('instrumentation.end.failure');
            }
        }
    }

    /**
     * @param non-empty-string             $name
     * @param array<non-empty-string, int> $attributes
     */
    private function start(string $name, array $attributes): ?OpenSpan
    {
        if (FiberContext::isUnbound()) {
            return null;
        }

        try {
            $context = Context::getCurrent();
            $parent = Span::fromContext($context);
            if (!$parent->getContext()->isValid() || SampledOut::is($parent) || LongRunningCommandSpan::isCurrent($context) || !$this->isEnabled()) {
                return null;
            }

            $span = $this->getTracer()->spanBuilder($name)->setAttributes($attributes)->startSpan();

            return OpenSpan::activate($this, $span);
        } catch (\Throwable) {
            Health::record('instrumentation.start.failure');

            return null;
        }
    }
}
