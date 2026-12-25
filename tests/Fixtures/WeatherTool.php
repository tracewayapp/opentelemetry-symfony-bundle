<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

use OpenTelemetry\API\Globals;

final class WeatherTool
{
    public function __invoke(string $city): string
    {
        Globals::tracerProvider()->getTracer('app')->spanBuilder('weather lookup')->startSpan()->end();

        return 'nowhere' === $city ? throw new \DomainException('unknown city') : 'sunny';
    }
}
