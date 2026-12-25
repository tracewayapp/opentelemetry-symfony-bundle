<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TraceableTagAwareAdapter;
use Symfony\Component\Cache\DataCollector\CacheDataCollector;
use Symfony\Component\Cache\DependencyInjection\CacheCollectorPass;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Cache\NamespacedPoolInterface;
use Traceway\OpenTelemetryBundle\Cache\TraceableCachePool;
use Traceway\OpenTelemetryBundle\Cache\TraceableNamespacedCachePool;
use Traceway\OpenTelemetryBundle\Cache\TraceableNamespacedTagAwareCachePool;
use Traceway\OpenTelemetryBundle\Cache\TraceableTagAwareCachePool;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\CacheTracingPass;

final class CacheTracingPassTest extends TestCase
{
    public function testDecoratesCachePool(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', true);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');

        $poolDef = new Definition(FilesystemAdapter::class);
        $poolDef->addTag('cache.pool', ['name' => 'cache.app']);
        $container->setDefinition('cache.app', $poolDef);

        $pass = new CacheTracingPass();
        $pass->process($container);

        self::assertTrue($container->hasDefinition('cache.app.otel'));

        $decorator = $container->getDefinition('cache.app.otel');
        $expectedClass = interface_exists(NamespacedPoolInterface::class) && is_subclass_of(FilesystemAdapter::class, NamespacedPoolInterface::class)
            ? TraceableNamespacedCachePool::class
            : TraceableCachePool::class;
        self::assertSame($expectedClass, $decorator->getClass());
        self::assertSame('test-tracer', $decorator->getArgument('$tracerName'));
        self::assertSame('cache.app', $decorator->getArgument('$poolName'));
    }

    public function testDecoratesCachePoolDefinedAsChildDefinition(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', true);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');

        $adapterDef = new Definition(FilesystemAdapter::class);
        $adapterDef->setAbstract(true);
        $container->setDefinition('cache.adapter.filesystem', $adapterDef);

        $poolDef = new ChildDefinition('cache.adapter.filesystem');
        $poolDef->addTag('cache.pool', ['name' => 'cache.app']);
        $container->setDefinition('cache.app', $poolDef);

        $pass = new CacheTracingPass();
        $pass->process($container);

        $decorator = $container->getDefinition('cache.app.otel');
        $expectedClass = interface_exists(NamespacedPoolInterface::class) && is_subclass_of(FilesystemAdapter::class, NamespacedPoolInterface::class)
            ? TraceableNamespacedCachePool::class
            : TraceableCachePool::class;
        self::assertSame($expectedClass, $decorator->getClass());
        self::assertSame('test-tracer', $decorator->getArgument('$tracerName'));
        self::assertSame('cache.app', $decorator->getArgument('$poolName'));
    }

    public function testPoolNamePrefersTagNameAttributeOverServiceId(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', true);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');

        // In real kernels CachePoolPass strips `name` first; this pins the fallback for custom orderings.
        $poolDef = new Definition(FilesystemAdapter::class);
        $poolDef->addTag('cache.pool', ['name' => 'my_pool']);
        $container->setDefinition('.my_pool.inner', $poolDef);

        $pass = new CacheTracingPass();
        $pass->process($container);

        $decorator = $container->getDefinition('.my_pool.inner.otel');
        self::assertSame('my_pool', $decorator->getArgument('$poolName'));
    }

    public function testDecoratesTagAwarePool(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', true);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');

        $poolDef = new Definition(TagAwareAdapter::class);
        $poolDef->addTag('cache.pool', ['name' => 'cache.app.taggable']);
        $container->setDefinition('cache.app.taggable', $poolDef);

        $pass = new CacheTracingPass();
        $pass->process($container);

        self::assertTrue($container->hasDefinition('cache.app.taggable.otel'));

        $decorator = $container->getDefinition('cache.app.taggable.otel');
        $expectedClass = interface_exists(NamespacedPoolInterface::class) && is_subclass_of(TagAwareAdapter::class, NamespacedPoolInterface::class)
            ? TraceableNamespacedTagAwareCachePool::class
            : TraceableTagAwareCachePool::class;
        self::assertSame($expectedClass, $decorator->getClass());
    }

    public function testSymfonyProfilerKeepsTraceableTagAwarePoolTagAware(): void
    {
        $container = new ContainerBuilder();

        $poolDef = new Definition(TraceableTagAwareCachePool::class);
        $poolDef->addTag('cache.pool', ['name' => 'cache.app.taggable']);
        $container->setDefinition('cache.app.taggable', $poolDef);
        $container->setDefinition('data_collector.cache', new Definition(CacheDataCollector::class));

        $collectorPass = new CacheCollectorPass();
        $collectorPass->process($container);

        $decorator = $container->getDefinition('cache.app.taggable');
        self::assertSame(TraceableTagAwareAdapter::class, $decorator->getClass());
    }

    public function testSkipsWhenDisabled(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', false);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');

        $poolDef = new Definition(FilesystemAdapter::class);
        $poolDef->addTag('cache.pool');
        $container->setDefinition('cache.app', $poolDef);

        $pass = new CacheTracingPass();
        $pass->process($container);

        self::assertFalse($container->hasDefinition('cache.app.otel'));
    }

    public function testSkipsWhenParameterMissing(): void
    {
        $container = new ContainerBuilder();

        $poolDef = new Definition(FilesystemAdapter::class);
        $poolDef->addTag('cache.pool');
        $container->setDefinition('cache.app', $poolDef);

        $pass = new CacheTracingPass();
        $pass->process($container);

        self::assertFalse($container->hasDefinition('cache.app.otel'));
    }

    public function testSkipsExcludedPools(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', true);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');
        $container->setParameter('open_telemetry.cache_excluded_pools', ['cache.system']);

        $systemDef = new Definition(FilesystemAdapter::class);
        $systemDef->addTag('cache.pool', ['name' => 'cache.system']);
        $container->setDefinition('cache.system', $systemDef);

        $appDef = new Definition(FilesystemAdapter::class);
        $appDef->addTag('cache.pool', ['name' => 'cache.app']);
        $container->setDefinition('cache.app', $appDef);

        $pass = new CacheTracingPass();
        $pass->process($container);

        self::assertFalse($container->hasDefinition('cache.system.otel'));
        self::assertTrue($container->hasDefinition('cache.app.otel'));
    }

    public function testUsesServiceIdAsPoolNameFallback(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', true);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');

        $poolDef = new Definition(FilesystemAdapter::class);
        $poolDef->addTag('cache.pool');
        $container->setDefinition('app.my_custom_cache', $poolDef);

        $pass = new CacheTracingPass();
        $pass->process($container);

        $decorator = $container->getDefinition('app.my_custom_cache.otel');
        self::assertSame('app.my_custom_cache', $decorator->getArgument('$poolName'));
    }

    public function testTheTagAwarePoolsFrameworkBundleRegistersAreTraced(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', true);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');
        $container->setParameter('open_telemetry.cache_excluded_pools', ['noisy']);
        $container->register('cache.app.taggable', TagAwareAdapter::class)->addTag('cache.taggable', ['pool' => 'cache.app']);
        $container->register('.noisy.taggable', TagAwareAdapter::class)->addTag('cache.taggable', ['pool' => 'noisy']);

        (new CacheTracingPass())->process($container);

        self::assertSame('cache.app', $container->getDefinition('cache.app.taggable.otel')->getArgument('$poolName'));
        self::assertFalse($container->hasDefinition('.noisy.taggable.otel'));
    }

    public function testPoolsWithEarlyExpirationAreLeftAlone(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.cache_enabled', true);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');
        $container->register('app.early', FilesystemAdapter::class)->addTag('cache.pool')->addMethodCall('setCallbackWrapper', [new Reference('dispatcher')]);

        (new CacheTracingPass())->process($container);

        self::assertFalse($container->hasDefinition('app.early.otel'));
    }
}
