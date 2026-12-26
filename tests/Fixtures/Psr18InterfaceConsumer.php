<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

use Psr\Http\Client\ClientInterface;

final class Psr18InterfaceConsumer
{
    public function __construct(
        public readonly ClientInterface $client,
        public readonly ?\stdClass $unrelated = null,
    ) {
    }
}
