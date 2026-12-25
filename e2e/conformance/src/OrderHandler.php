<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Conformance;

final class OrderHandler
{
    public function __invoke(Order $order): void
    {
        if (!$order->isValid) {
            throw new \DomainException('Order refused');
        }
    }
}
