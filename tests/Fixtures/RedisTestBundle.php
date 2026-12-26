<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Fixtures;

use Predis\Client;
use Predis\Connection\ConnectionInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class RedisTestBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        $container->register('test.redis.connection', ConnectionInterface::class)->setSynthetic(true)->setPublic(true);
        $container->register('test.redis.client', Client::class)->setArguments([new Reference('test.redis.connection')])->setPublic(true);
        $container->setAlias('test.redis.alias', 'test.redis.client')->setPublic(true);
        $container->register('test.redis.other', Client::class)->setPublic(true);
        if (class_exists(\Redis::class)) {
            $container->register('test.redis.native', \Redis::class)->setPublic(true);
        }
    }
}
