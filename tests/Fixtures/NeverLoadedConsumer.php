<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

/** Only ever the class of an abstract definition: a test fails when the container compiler loads it. */
final class NeverLoadedConsumer
{
    public function __construct(
        public readonly PlainPsr18Client $client,
    ) {
    }
}
