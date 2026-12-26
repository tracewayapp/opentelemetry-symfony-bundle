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
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

final class ComparisonKernel extends Kernel
{
    use MicroKernelTrait;

    public function __construct(private readonly string $variant)
    {
        parent::__construct('prod', false);
    }

    public function getProjectDir(): string
    {
        return __DIR__.'/projects/'.$this->variant;
    }

    public function getCacheDir(): string
    {
        return '/tmp/'.$this->variant.'/cache';
    }

    public function getLogDir(): string
    {
        return '/tmp/'.$this->variant.'/log';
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
        $container->extension('framework', [
            'secret' => 'comparison',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
        ]);

        if ('worldia' === $this->variant) {
            $container->extension('instrumentation', [
                'logging' => ['enabled' => false],
                'metrics' => ['enabled' => false],
            ]);
            // Worldia injects the provider. Supply the same in-memory SDK used by the other projects.
            $container->services()->set(TracerProviderInterface::class, TracerProvider::class)
                ->factory([Globals::class, 'tracerProvider'])
                ->public();
        } elseif ('traceway' === $this->variant) {
            $container->extension('open_telemetry', [
                'logs' => ['correlation' => false],
                'metrics' => ['enabled' => false],
            ]);
        }

        $container->services()->set(ItemController::class)->tag('controller.service_arguments')->public();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('item', '/items/{id}')->controller(ItemController::class);
    }
}

final class ItemController
{
    public function __invoke(string $id): Response
    {
        return new Response('item '.$id);
    }
}
