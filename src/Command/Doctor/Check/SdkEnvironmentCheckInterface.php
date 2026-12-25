<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check;

/** Checks of OTEL_* variables, all of which the SDK ignores when OTEL_CONFIG_FILE names a configuration file. */
interface SdkEnvironmentCheckInterface extends CheckInterface
{
}
