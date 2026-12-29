<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Conformance;

use Doctrine\DBAL\Connection;
use GuzzleHttp\Client;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class ConformanceKernel extends Kernel
{
    use MicroKernelTrait;

    public const UPSTREAM = '127.0.0.1:28431';

    public function registerBundles(): iterable
    {
        return [new FrameworkBundle(), new MonologBundle(), new OpenTelemetryBundle()];
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    private function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'conformance',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
            'http_client' => true,
            'mailer' => ['dsn' => 'null://null', 'message_bus' => false],
            'messenger' => ['transports' => ['async' => 'in-memory://'], 'routing' => [Order::class => 'async']],
            'notifier' => ['enabled' => true],
            'rate_limiter' => ['orders' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute', 'lock_factory' => null]],
        ]);
        $container->extension('monolog', ['handlers' => ['none' => ['type' => 'null']]]);
        $worker = 'worker' === $this->environment;
        $container->extension('open_telemetry', [
            'diagnostics' => [
                'enabled' => $worker,
                'token' => $worker ? '%env(TRACEWAY_TEST_TOKEN)%' : '',
                'max_statements' => 1,
                'capture_cache' => true,
                'capture_kernel_events' => true,
            ],
            'traces' => [
                'kernel' => $worker ? false : ['mode' => getenv('TRACEWAY_KERNEL_MODE') ?: 'full'],
                'notifier' => !$worker,
                'rate_limiter' => !$worker,
                'max_spans_per_trace' => $worker ? 10 : 0,
                'cache' => ['psr6' => $worker, 'min_duration_ms' => $worker ? 1000 : 0],
                'baggage' => ['enabled' => $worker, 'allowed_keys' => ['experiment']],
                'doctrine' => [
                    'record_statements' => $worker ? false : 'sanitized',
                    'max_spans_per_trace' => $worker ? 2 : 0,
                    'diagnostics' => ['enabled' => $worker, 'repeat_threshold' => 2],
                ],
                'captured_request_headers' => ['X-Tenant', 'X-Traceway-Diagnostics'],
            ],
            'metrics' => ['enabled' => true, 'health' => true, 'messenger' => ['enabled' => true, 'worker' => !$worker], 'doctrine' => true, 'http_server' => true, 'http_client' => true, 'mailer' => true],
            'logs' => ['export' => ['enabled' => true, 'level' => 'error']],
        ]);

        $services = $container->services();
        $services->set(OrderHandler::class)->tag('messenger.message_handler');
        $services->set(ImportCommand::class)->tag('console.command');
        $services->set(CleanupHandler::class)->tag('messenger.message_handler');
        $services->set(CleanupSchedule::class)->tag('scheduler.schedule_provider', ['name' => 'default']);
        $services->set(Client::class);
        $services->set(Connection::class)
            ->factory([DatabaseFactory::class, 'create'])
            ->args([service('open_telemetry.doctrine.tracing_middleware'), service('open_telemetry.doctrine.metrics_middleware')]);
        $services->set(Environment::class)
            ->args([inline_service(ArrayLoader::class)->args([['page' => '{% include "part" %}', 'part' => 'part']])])
            ->call('addExtension', [service('open_telemetry.twig.extension')]);
        $services->set(ShopController::class)
            ->args([
                'http://'.self::UPSTREAM,
                service('http_client'),
                service(Client::class),
                service('cache.app.taggable'),
                service(Connection::class),
                service(Environment::class),
                service('messenger.default_bus'),
                service('mailer.mailer'),
                service('logger'),
                service('open_telemetry.tracing'),
                service('open_telemetry.baggage'),
                service(NotifierInterface::class),
                service(RateLimiterFactoryInterface::class.' $ordersLimiter'),
            ])
            ->tag('controller.service_arguments')
            ->public();
        foreach (['messenger.transport.async', 'messenger.transport.scheduler_default', 'messenger.default_bus', 'event_dispatcher'] as $id) {
            $services->alias('conformance.'.$id, $id)->public();
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        if ('worker' === $this->environment) {
            $routes->add('items', '/items/{id}')->controller([ShopController::class, 'item']);
        } else {
            $routes->add('checkout', '/checkout/{id}')->controller([ShopController::class, 'checkout']);
        }
        $routes->add('fail', '/fail')->controller([ShopController::class, 'fail']);
        $routes->add('stream', '/stream')->controller([ShopController::class, 'stream']);
    }
}
