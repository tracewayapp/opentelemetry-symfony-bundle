<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Functional;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableMiddleware;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\RuntimeOptionsBundle;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Tests\Profiling\Fixtures\ProfileCollector;
use Traceway\OpenTelemetryBundle\Twig\OpenTelemetryTwigExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RuntimeConfigurationTest extends TestCase
{
    use OTelTestTrait;

    public function testOneCompiledContainerSupportsDifferentDeploymentsAndPerOperationDecisions(): void
    {
        $this->setUpOTel();
        $active = ['active' => '%env(bool:TRACEWAY_RUNTIME_TEST)%'];
        $kernel = new OpenTelemetryTestKernel([
            'traces' => [
                'kernel' => ['mode' => 'controller'],
                'cache' => $active,
                'twig' => $active,
                'doctrine' => $active,
            ],
            'profiling' => $active + ['transport' => ProfileCollector::class, 'request_rate' => 1.0, 'frequency' => 500],
        ], [new RuntimeOptionsBundle()], ['cache' => ['app' => 'cache.adapter.array']]);

        $previous = $_SERVER['TRACEWAY_RUNTIME_TEST'] ?? null;
        try {
            $_SERVER['TRACEWAY_RUNTIME_TEST'] = 'false';
            $kernel->boot();
            $container = $kernel->getContainer();
            $switch = $container->get(InstrumentationSwitchInterface::class);
            $switch->active = true;
            $this->request($kernel, false);
            self::assertSame([], $switch->calls);
            self::assertFalse($container->initialized(ProfileCollector::class));
            $kernel->shutdown();

            // Reuse the dumped PHP with a new environment, then flip the service
            // decision between requests without rebooting the second kernel.
            $_SERVER['TRACEWAY_RUNTIME_TEST'] = 'true';
            $kernel->boot();
            $second = $kernel->getContainer();
            self::assertSame($container::class, $second::class);
            $switch = $second->get(InstrumentationSwitchInterface::class);
            $this->request($kernel, false);
            self::assertContains('profiling.request', $switch->calls);
            self::assertFalse($second->initialized(ProfileCollector::class));
            self::assertContains('cache.get', $switch->calls);
            self::assertContains('doctrine.query', $switch->calls);
            self::assertContains('twig.render', $switch->calls);
            $switch->active = true;
            $this->request($kernel, true);
            if (\extension_loaded('excimer')) {
                self::assertSame(['route' => 'products'], $second->get(ProfileCollector::class)->profile?->labels);
            }
        } finally {
            $kernel->shutdown();
            unset($_SERVER['TRACEWAY_RUNTIME_TEST']);
            if (null !== $previous) {
                $_SERVER['TRACEWAY_RUNTIME_TEST'] = $previous;
            }
            $this->tearDownOTel();
        }
    }

    private function request(OpenTelemetryTestKernel $kernel, bool $enabled): void
    {
        $request = Request::create('/products');
        $request->attributes->set('_route', 'products');
        $request->attributes->set('_controller', static function () use ($kernel): Response {
            $services = $kernel->getContainer()->get('test.service_container');
            $cache = $services->get('cache.app');
            $config = new Configuration();
            $config->setMiddlewares([$services->get(TraceableMiddleware::class)]);
            $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
            $value = $connection->executeQuery('SELECT 42')->fetchOne();
            $twig = new Environment(new ArrayLoader(['page' => '{{ value }}']));
            $twig->addExtension($services->get(OpenTelemetryTwigExtension::class));
            if (\extension_loaded('excimer')) {
                $until = hrtime(true) + 20_000_000;
                do {
                    usleep(2000);
                } while (hrtime(true) < $until);
            }

            return new Response($twig->render('page', ['value' => $cache->get('item', static fn () => $value)]));
        });

        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame('42', $response->getContent());
        self::assertNull(Context::storage()->scope());
        $spans = $this->exporter->getStorage()->exchangeArray([]);
        $server = array_pop($spans);
        self::assertSame(SpanKind::KIND_SERVER, $server->getKind());
        self::assertSame($enabled ? 1 : null, $server->getAttributes()->get('traceway.cache.misses'));
        self::assertSame($enabled ? 1 : null, $server->getAttributes()->get('traceway.db.query.count'));
        $controller = array_pop($spans);
        self::assertSame($server->getSpanId(), $controller->getParentSpanId());
        self::assertSame('closure', $controller->getName());
        $names = array_map(static fn ($span) => $span->getName(), $spans);
        if ($enabled) {
            self::assertContains('cache.get', $names);
            self::assertContains('twig.render page', $names);
        } else {
            self::assertSame([], $names);
        }
    }
}
