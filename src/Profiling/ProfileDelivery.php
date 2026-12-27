<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Profiling;

enum ProfileDelivery
{
    /** The receiver acknowledged the profile. */
    case Accepted;
    /** The full payload was handed off, but acknowledgment is still pending. */
    case Pending;
    case Failed;
    case TimedOut;
    case Full;
}
