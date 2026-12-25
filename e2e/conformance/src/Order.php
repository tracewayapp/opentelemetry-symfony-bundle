<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Conformance;

final class Order
{
    public function __construct(
        public readonly bool $isValid = true,
    ) {
    }
}
