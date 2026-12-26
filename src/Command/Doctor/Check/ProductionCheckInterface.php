<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check;

/** Run for --production or when selected by name with --only. */
interface ProductionCheckInterface extends CheckInterface
{
}
