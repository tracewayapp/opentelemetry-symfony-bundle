<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\E2E;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

final class E2EKernel extends BaseKernel
{
    use MicroKernelTrait;

    /** The kernel environment that has the bundle's sdk section configured. */
    public const PROTECTED = 'protected';

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new OpenTelemetryBundle();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'e2e',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'router' => ['utf8' => true],
            'cache' => ['app' => 'cache.adapter.filesystem'],
        ]);

        $container->extension('open_telemetry', [
            'traces' => [
                'doctrine' => ['max_spans_per_trace' => HelloController::MAX_DB_SPANS],
                'kernel' => ['enabled' => true],
            ],
            // What DEPLOYMENT.md recommends; failures.php runs with it and without it.
            'sdk' => self::PROTECTED === $this->environment ? ['outage_protection' => ['enabled' => true], 'resource_attributes' => ['service.version' => '1.0']] : [],
        ]);

        $container->services()
            ->set('e2e.guzzle', \GuzzleHttp\Client::class)
            ->set(HelloController::class)
            ->autowire()
            ->arg('$guzzle', service('e2e.guzzle'))
            ->tag('controller.service_arguments')
            ->set(PingController::class)
            ->autowire()
            ->tag('controller.service_arguments');
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('hello', '/hello/{name}')->controller(HelloController::class);
        $routes->add('ping', '/ping')->controller(PingController::class);
    }
}
