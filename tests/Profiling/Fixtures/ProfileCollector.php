<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Profiling\Fixtures;

use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\Profiling\Profile;
use Traceway\OpenTelemetryBundle\Profiling\ProfileDelivery;
use Traceway\OpenTelemetryBundle\Profiling\ProfileLabelProviderInterface;
use Traceway\OpenTelemetryBundle\Profiling\ProfileTransportInterface;

final class ProfileCollector implements ProfileTransportInterface, ProfileLabelProviderInterface
{
    public ?Profile $profile = null;

    public function __construct(private readonly ProfileDelivery $delivery)
    {
    }

    public function labels(Request $request): array
    {
        return ['route' => $request->attributes->get('_route'), 'token' => 'sensitive'];
    }

    public function send(Profile $profile): ProfileDelivery
    {
        $this->profile = $profile;

        return $this->delivery;
    }
}
