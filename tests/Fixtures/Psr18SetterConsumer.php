<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

use Psr\Http\Client\ClientInterface;

final class Psr18SetterConsumer
{
    public function setClient(PlainPsr18Client $client): void
    {
    }

    public function neverCalledByTheContainer(PlainPsr18Client $client): void
    {
    }

    public function setAnyClient(ClientInterface|PlainPsr18Client $client): void
    {
    }
}
