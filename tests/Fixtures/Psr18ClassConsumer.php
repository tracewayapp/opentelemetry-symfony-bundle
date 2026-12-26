<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

/** Asks for its client by class, as autowired application code does. */
final class Psr18ClassConsumer
{
    public function __construct(
        public readonly PlainPsr18Client $client,
    ) {
    }
}
