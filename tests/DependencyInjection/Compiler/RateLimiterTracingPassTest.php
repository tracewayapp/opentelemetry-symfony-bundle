<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\RateLimiterTracingPass;
use Traceway\OpenTelemetryBundle\RateLimiter\TraceableRateLimiterFactory;
use Traceway\OpenTelemetryBundle\RateLimiter\TraceableStorage;

final class RateLimiterTracingPassTest extends TestCase
{
    public function testOnlyTheLimiterStorageArgumentIsWrappedWhenThereIsNoFactoryAlias(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.traces.rate_limiter.enabled', true);
        $shared = $container->register('shared.storage', InMemoryStorage::class);
        $storage = new Reference('shared.storage');
        $limiter = $container->setDefinition('limiter.orders', new ChildDefinition('limiter'));
        $limiter->replaceArgument(1, $storage);
        $other = $container->setDefinition('other', new ChildDefinition('other.parent'));
        $other->replaceArgument(1, $storage);

        (new RateLimiterTracingPass())->process($container);

        self::assertSame($shared, $container->getDefinition('shared.storage'));
        self::assertSame($storage, $other->getArgument(1));
        self::assertSame($limiter, $container->getDefinition('limiter.orders'));
        $wrapper = $container->getDefinition((string) $limiter->getArgument(1));
        self::assertSame(TraceableStorage::class, $wrapper->getClass());
        self::assertSame($storage, $wrapper->getArgument(0));
        self::assertSame('open_telemetry.internal_operation', (string) $wrapper->getArgument(1));
    }

    public function testInheritedAndInlineStorageAreLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.traces.rate_limiter.enabled', true);
        $inherited = $container->setDefinition('limiter.inherited', new ChildDefinition('limiter'));
        $inline = $container->setDefinition('limiter.inline', new ChildDefinition('limiter'));
        $storage = new Definition(InMemoryStorage::class);
        $inline->replaceArgument(1, $storage);
        $before = $container->getDefinitions();

        (new RateLimiterTracingPass())->process($container);

        self::assertSame($before, $container->getDefinitions());
        self::assertSame([], $inherited->getArguments());
        self::assertSame($storage, $inline->getArgument(1));
    }

    public function testNamedAliasesAndTheControllerLocatorShareOneWrapperWithoutDoubleTracingStorage(): void
    {
        if (!interface_exists(RateLimiterFactoryInterface::class)) {
            self::markTestSkipped('Named factory interfaces require Symfony 7.3 or newer.');
        }

        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.traces.rate_limiter.enabled', true);
        $storage = new Reference('shared.storage');
        $factory = $container->setDefinition('limiter.orders', new ChildDefinition('limiter'));
        $factory->replaceArgument(1, $storage)->addTag('rate_limiter', ['name' => 'orders'])->addTag('app.custom');
        $named = RateLimiterFactoryInterface::class.' $ordersLimiter';
        $target = '.'.RateLimiterFactoryInterface::class.' $orders';
        $concrete = RateLimiterFactory::class.' $ordersLimiter';
        $container->setAlias($named, 'limiter.orders')->setPublic(true);
        $container->setAlias($target, 'limiter.orders')->setPublic(false);
        $container->setAlias($concrete, 'limiter.orders');

        (new RateLimiterTracingPass())->process($container);

        $id = (string) $container->getAlias($named);
        self::assertSame($id, (string) $container->getAlias($target));
        self::assertTrue($container->getAlias($named)->isPublic());
        self::assertFalse($container->getAlias($target)->isPublic());
        self::assertSame('limiter.orders', (string) $container->getAlias($concrete));
        self::assertSame($storage, $factory->getArgument(1));
        self::assertSame(['app.custom' => [[]]], $factory->getTags());
        $wrapper = $container->getDefinition($id);
        self::assertSame(TraceableRateLimiterFactory::class, $wrapper->getClass());
        self::assertSame('limiter.orders', (string) $wrapper->getArgument(0));
        self::assertSame('open_telemetry.internal_operation', (string) $wrapper->getArgument(1));
        self::assertSame(['rate_limiter' => [['name' => 'orders']]], $wrapper->getTags());
    }
}
