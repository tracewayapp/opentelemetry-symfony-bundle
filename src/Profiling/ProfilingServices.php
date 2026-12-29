<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Profiling;

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;

/** @internal */
final class ProfilingServices
{
    /** @param array{transport: ?string} $profiling */
    public static function register(ContainerBuilder $container, Definition $subscriber, array $profiling): void
    {
        $container->registerForAutoconfiguration(ProfileLabelProviderInterface::class)->addTag('traceway.profile_label_provider');
        $subscriber->setArgument('$switch', new Reference(InstrumentationSwitchInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
        $subscriber->setArgument('$labelProviders', new TaggedIteratorArgument('traceway.profile_label_provider'));
        if (null !== $profiling['transport']) {
            $subscriber->setArgument('$profileTransport', new ServiceClosureArgument(new Reference($profiling['transport'])));
        }
    }
}
