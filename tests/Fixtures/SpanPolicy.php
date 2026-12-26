<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\SamplingVoterInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanAttributeProviderInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanNameResolverInterface;

final class SpanPolicy implements SamplingVoterInterface, SpanAttributeProviderInterface, SpanNameResolverInterface
{
    public function vote(string $name, int $kind, AttributesInterface $attributes): ?bool
    {
        return 'ignored' === $name ? false : null;
    }

    public function attributes(object $subject): array
    {
        return ['app.policy' => 'test'];
    }

    public function resolve(object $subject, string $default): ?string
    {
        return 'custom '.$default;
    }
}
