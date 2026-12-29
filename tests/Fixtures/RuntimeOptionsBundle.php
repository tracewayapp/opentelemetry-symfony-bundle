<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Profiling\ProfileDelivery;
use Traceway\OpenTelemetryBundle\Tests\Profiling\Fixtures\ProfileCollector;

final class RuntimeOptionsBundle extends Bundle implements InstrumentationSwitchInterface
{
    public bool $active = false;

    /** @var list<string> */
    public array $calls = [];

    public function build(ContainerBuilder $container): void
    {
        $container->register(InstrumentationSwitchInterface::class, self::class)->setPublic(true);
        $container->register(ProfileCollector::class, ProfileCollector::class)
            ->setArguments([ProfileDelivery::Accepted])
            ->setAutoconfigured(true)
            ->setPublic(true);
    }

    public function isActive(string $integration, string $operation): bool
    {
        $this->calls[] = $integration.'.'.$operation;

        return $this->active;
    }
}
