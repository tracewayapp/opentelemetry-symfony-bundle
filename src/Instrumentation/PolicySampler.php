<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SamplerFactory;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;

/** @internal */
final class PolicySampler implements SamplerInterface
{
    private ?SamplerInterface $delegate;

    /** @param iterable<SamplingVoterInterface> $voters */
    public function __construct(?SamplerInterface $delegate, private readonly iterable $voters, private readonly int $limit)
    {
        $this->delegate = $delegate;
    }

    /** @param AttributesInterface&iterable<mixed> $attributes */
    public function shouldSample(ContextInterface $parentContext, string $traceId, string $spanName, int $spanKind, AttributesInterface $attributes, array $links): SamplingResult
    {
        $parent = Span::fromContext($parentContext)->getContext();
        if (!$parent->isValid()) {
            try {
                foreach ($this->voters as $voter) {
                    $vote = $voter->vote($spanName, $spanKind, $attributes);
                    if (null !== $vote) {
                        return new SamplingResult($vote ? SamplingResult::RECORD_AND_SAMPLE : SamplingResult::DROP);
                    }
                }
            } catch (\Throwable) {
                Health::record('voter.failure');
            }
        }

        if (null === $this->delegate) {
            try {
                $this->delegate = (new SamplerFactory())->create();
            } catch (\Throwable) {
                $this->delegate = new ParentBased(new AlwaysOnSampler());
            }
        }
        $decision = $this->delegate->shouldSample($parentContext, $traceId, $spanName, $spanKind, $attributes, $links);
        if (0 === $this->limit || SamplingResult::DROP === $decision->getDecision()) {
            return $decision;
        }

        $main = MainSpan::fromContext($parentContext);
        if (null !== $main && $main->getContext()->getTraceId() === $traceId && $main->isRecording()) {
            $totals = MainSpanTotals::forSpan($main);
            if ($totals->spans >= $this->limit) {
                ++$totals->dropped;
                Health::record('span.limit');

                return new SamplingResult(SamplingResult::DROP, [], $parent->getTraceState());
            }
            ++$totals->spans;
        }

        return $decision;
    }

    public function getDescription(): string
    {
        return 'TracewayPolicySampler';
    }
}
