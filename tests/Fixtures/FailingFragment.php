<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

use Symfony\Component\HttpFoundation\Response;

final class FailingFragment
{
    public static function render(): Response
    {
        throw new \DomainException('fragment failed');
    }
}
