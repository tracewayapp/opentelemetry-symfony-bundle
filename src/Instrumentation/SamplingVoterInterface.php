<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;

interface SamplingVoterInterface
{
    /**
     * Called for root spans only. Return null to defer to another voter or the SDK sampler.
     *
     * @param AttributesInterface&iterable<mixed> $attributes
     */
    public function vote(string $name, int $kind, AttributesInterface $attributes): ?bool;
}
