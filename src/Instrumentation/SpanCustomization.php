<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\SpanInterface;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/** @internal */
final class SpanCustomization
{
    /**
     * @param iterable<SpanAttributeProviderInterface> $providers
     * @param iterable<SpanNameResolverInterface>      $resolvers
     */
    public function __construct(private readonly iterable $providers, private readonly iterable $resolvers)
    {
    }

    public function apply(SpanInterface $span, object $subject, string $name): void
    {
        if (!$span->isRecording()) {
            return;
        }

        try {
            foreach ($this->providers as $provider) {
                $span->setAttributes(Utf8::attributes($provider->attributes($subject)));
            }
            foreach ($this->resolvers as $resolver) {
                $custom = $resolver->resolve($subject, $name);
                if (null !== $custom && '' !== trim($custom)) {
                    $span->updateName(Utf8::scrub($custom));
                    break;
                }
            }
        } catch (\Throwable) {
            Health::record('customization.failure');
        }
    }
}
