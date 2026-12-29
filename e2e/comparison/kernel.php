<?php

declare(strict_types=1);

namespace Traceway\Comparison;

use Instrumentation\InstrumentationBundle;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Contracts\Cache\CacheInterface;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class ComparisonKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $variant, private readonly string $scenario)
    {
        parent::__construct('prod', false);
    }

    public function getProjectDir(): string
    {
        return __DIR__.'/projects/'.$this->variant;
    }

    public function getCacheDir(): string
    {
        return '/tmp/'.$this->variant.'-'.$this->scenario.'/cache';
    }

    public function getLogDir(): string
    {
        return '/tmp/'.$this->variant.'-'.$this->scenario.'/log';
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        if ('worldia' === $this->variant) {
            yield new InstrumentationBundle();
        } elseif ('traceway' === $this->variant) {
            yield new OpenTelemetryBundle();
        }
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $cache = str_starts_with($this->scenario, 'cache');
        $options = [];
        if ($cache) {
            // Every request starts with an empty pool. Only the first of 20 reads misses.
            $options['cache'] = [
                'enabled' => true,
                'min_duration_ms' => 'cache-filtered' === $this->scenario ? 1000 : 0,
                'misses_are_spans' => true,
            ];
        }

        $container->extension('framework', [
            'secret' => 'comparison',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
            'cache' => ['app' => 'cache.adapter.array'],
        ]);

        if ('worldia' === $this->variant) {
            $container->extension('instrumentation', [
                'tracing' => $options,
                'logging' => ['enabled' => false],
                'metrics' => ['enabled' => false],
            ]);
            // Worldia injects the provider. Supply the same in-memory SDK used by the other projects.
            $container->services()->set(TracerProviderInterface::class, TracerProvider::class)
                ->factory([Globals::class, 'tracerProvider'])
                ->public();
        } elseif ('traceway' === $this->variant) {
            if ($cache || 'controller' === $this->scenario) {
                $options['kernel'] = ['mode' => 'controller'];
            }
            $container->extension('open_telemetry', [
                'traces' => $options,
                'logs' => ['correlation' => false],
                'metrics' => ['enabled' => false],
            ]);
        }

        $container->services()->set(ItemController::class)
            ->args([$cache ? service('cache.app') : null])
            ->tag('controller.service_arguments')
            ->public();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('item', '/items/{id}')->controller(ItemController::class);
    }
}

final class ItemController
{
    public function __construct(private readonly ?CacheInterface $cache)
    {
    }

    public function __invoke(string $id): Response
    {
        if (null !== $this->cache) {
            for ($i = 0; $i < 20; ++$i) {
                if (42 !== $this->cache->get('item.'.$id, static fn (): int => 42)) {
                    throw new \RuntimeException('Unexpected cache value.');
                }
            }
        }

        return new Response('item '.$id);
    }
}
