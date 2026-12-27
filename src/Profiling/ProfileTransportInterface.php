<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Profiling;

interface ProfileTransportInterface
{
    /** Called at kernel.terminate. Bound any work and report the status before the span ends. */
    public function send(Profile $profile): ProfileDelivery;
}
