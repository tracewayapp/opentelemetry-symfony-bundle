<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class OptionalIntegrationsBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->setAlias('test.notifier', NotifierInterface::class)->setPublic(true);
        $container->setAlias('test.native_notifier', 'notifier')->setPublic(true);
        $container->setAlias('test.native_factory', 'limiter.orders')->setPublic(true);
        $container->setAlias('test.orders', interface_exists(RateLimiterFactoryInterface::class) ? RateLimiterFactoryInterface::class.' $ordersLimiter' : 'limiter.orders')->setPublic(true);
    }
}
