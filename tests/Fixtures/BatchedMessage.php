<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

final class BatchedMessage
{
    public function __construct(
        public readonly string $id,
    ) {
    }
}
