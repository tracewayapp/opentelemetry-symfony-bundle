<?php

declare(strict_types=1);

namespace Traceway\GrpcTest;

use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;
use Traceway\OpenTelemetryBundle\TracingInterface;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class App extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new MonologBundle(), new OpenTelemetryBundle()];
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return '/tmp/cache';
    }

    public function getLogDir(): string
    {
        return '/tmp/log';
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'grpc-fixture',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
        ]);
        $container->extension('monolog', ['handlers' => ['none' => ['type' => 'null']]]);
        $container->extension('open_telemetry', [
            'metrics' => ['enabled' => true, 'http_server' => true, 'temporality' => 'delta'],
            'logs' => ['export' => ['enabled' => true, 'level' => 'notice']],
        ]);
        $container->services()->set(Checkout::class)
            ->args([service('open_telemetry.tracing'), service('logger')])
            ->tag('controller.service_arguments')
            ->public();
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('checkout', '/checkout/{state}')->controller(Checkout::class);
    }
}

final class Checkout
{
    public function __construct(
        private readonly TracingInterface $tracing,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function __invoke(string $state): Response
    {
        try {
            $this->tracing->trace('checkout.reserve', function () use ($state): void {
                $this->logger->notice('Reservation attempted', ['state' => $state]);
                if ('unavailable' === $state) {
                    throw new \RuntimeException('Inventory unavailable');
                }
            });

            return new Response('reserved');
        } catch (\RuntimeException $failure) {
            return new Response($failure->getMessage(), 503);
        }
    }
}
