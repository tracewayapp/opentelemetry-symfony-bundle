<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Functional;

use Monolog\Logger;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Logs\Exporter\InMemoryExporter;
use OpenTelemetry\SDK\Logs\LoggerProvider;
use OpenTelemetry\SDK\Logs\Processor\SimpleLogRecordProcessor;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Contracts\Cache\CacheInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckRunner;
use Traceway\OpenTelemetryBundle\Command\DoctorCommand;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\MeteredMiddleware as DoctrineMeteredMiddleware;
use Traceway\OpenTelemetryBundle\EventDispatcher\TraceableEventDispatcher;
use Traceway\OpenTelemetryBundle\EventSubscriber\ConsoleSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetryMetricsSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OtelLoggerFlushSubscriber;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMetricsMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;
use Traceway\OpenTelemetryBundle\Metrics\MeterRegistry;
use Traceway\OpenTelemetryBundle\Metrics\MeterRegistryInterface;
use Traceway\OpenTelemetryBundle\Monolog\OtelLogHandler;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\SpanPolicy;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\TenantSpanProcessor;
use Traceway\OpenTelemetryBundle\Tracing;
use Traceway\OpenTelemetryBundle\TracingInterface;
use Traceway\OpenTelemetryBundle\XRay\XRayBootstrapper;

final class BundleBootTest extends TestCase
{
    private ?OpenTelemetryTestKernel $kernel = null;

    /** @var callable|null */
    private mixed $previousExceptionHandler = null;

    protected function setUp(): void
    {
        $this->previousExceptionHandler = set_exception_handler(null);
        restore_exception_handler();
    }

    protected function tearDown(): void
    {
        if (null !== $this->kernel) {
            $this->kernel->shutdown();
            $this->kernel = null;
        }

        // Restore exception handler to the state before the test
        set_exception_handler($this->previousExceptionHandler);
    }

    public function testDefaultConfigBootsSuccessfully(): void
    {
        $container = $this->boot();

        self::assertInstanceOf(Tracing::class, $container->get(TracingInterface::class));
    }

    public function testCoreServicesAreWired(): void
    {
        $container = $this->boot();

        self::assertInstanceOf(OpenTelemetrySubscriber::class, $container->get(OpenTelemetrySubscriber::class));
        self::assertInstanceOf(ConsoleSubscriber::class, $container->get(ConsoleSubscriber::class));
        self::assertInstanceOf(OpenTelemetryMiddleware::class, $container->get(OpenTelemetryMiddleware::class));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testExportedLogsHaveTheirPlaceholdersFilledIn(): void
    {
        $exporter = new InMemoryExporter();
        Globals::reset();
        Globals::registerInitializer(static fn (Configurator $configurator) => $configurator->withLoggerProvider(LoggerProvider::builder()->addLogRecordProcessor(new SimpleLogRecordProcessor($exporter))->build()));

        try {
            $container = $this->boot(['logs' => ['export' => ['enabled' => true]]], [new MonologBundle()]);
            $handler = $container->get(OtelLogHandler::class);
            self::assertInstanceOf(OtelLogHandler::class, $handler);
            (new Logger('router', [$handler]))->info('Matched route "{route}".', ['route' => 'home']);

            self::assertSame('Matched route "home".', $exporter->getStorage()[0]->getBody());
        } finally {
            Globals::reset();
        }
    }

    public function testDoctorCommandIsWired(): void
    {
        $container = $this->boot();

        self::assertInstanceOf(DoctorCommand::class, $container->get(DoctorCommand::class));
        self::assertInstanceOf(CheckRunner::class, $container->get(CheckRunner::class));
    }

    public function testDoctorParametersAreSet(): void
    {
        $container = $this->boot();

        // The 6 parameters added for the doctor command must be set so checks can read them.
        self::assertTrue($container->getParameter('open_telemetry.traces.enabled'));
        self::assertSame('w3c', $container->getParameter('open_telemetry.traces.propagator'));
        self::assertSame('default', $container->getParameter('open_telemetry.traces.id_generator'));
        self::assertTrue($container->getParameter('open_telemetry.traces.messenger.enabled'));
        self::assertFalse($container->getParameter('open_telemetry.metrics.enabled'));
        self::assertFalse($container->getParameter('open_telemetry.logs.export.enabled'));
    }

    public function testTracesDisabledRemovesSubscriber(): void
    {
        $container = $this->boot(['traces' => ['enabled' => false]]);

        self::assertFalse($container->has(OpenTelemetrySubscriber::class));
        self::assertInstanceOf(Tracing::class, $container->get(TracingInterface::class));
    }

    public function testKernelTracingLeavesTheEventDispatcherAloneByDefault(): void
    {
        $container = $this->boot();

        self::assertNotInstanceOf(TraceableEventDispatcher::class, $container->get('event_dispatcher'));
    }

    public function testKernelTracingDecoratesTheEventDispatcher(): void
    {
        $container = $this->boot(['traces' => ['kernel' => ['enabled' => true]]]);

        $dispatcher = $container->get('event_dispatcher');
        self::assertInstanceOf(TraceableEventDispatcher::class, $dispatcher);
        // RegisterListenersPass registered the application's listeners, lazily, through the decorator.
        self::assertNotEmpty($dispatcher->getListeners(KernelEvents::REQUEST));
        self::assertNotNull($dispatcher->getListenerPriority(KernelEvents::REQUEST, $dispatcher->getListeners(KernelEvents::REQUEST)[0]));

        $container->get('services_resetter')->reset();
    }

    public function testConsoleDisabledRemovesSubscriber(): void
    {
        $container = $this->boot(['traces' => ['console' => ['enabled' => false]]]);

        self::assertFalse($container->has(ConsoleSubscriber::class));
    }

    public function testMessengerDisabledRemovesMiddleware(): void
    {
        $container = $this->boot(['traces' => ['messenger' => ['enabled' => false]]]);

        self::assertFalse($container->has(OpenTelemetryMiddleware::class));
    }

    public function testCustomTracerNameWired(): void
    {
        $this->boot(['traces' => ['tracer_name' => 'my-app']]);

        self::assertSame(
            'my-app',
            $this->kernel->getContainer()->getParameter('open_telemetry.tracer_name'),
        );
    }

    public function testAllFeaturesDisabledStillBoots(): void
    {
        $container = $this->boot([
            'traces' => [
                'enabled' => false,
                'console' => ['enabled' => false],
                'messenger' => ['enabled' => false],
                'http_client' => ['enabled' => false],
                'doctrine' => ['enabled' => false],
                'cache' => ['enabled' => false],
                'twig' => ['enabled' => false],
            ],
            'logs' => [
                'correlation' => ['enabled' => false],
                'export' => ['enabled' => false],
            ],
        ]);

        self::assertInstanceOf(Tracing::class, $container->get(TracingInterface::class));
    }

    public function testLogExportBootsWithMonologBundle(): void
    {
        $container = $this->boot(
            ['logs' => ['export' => ['enabled' => true]]],
            [new MonologBundle()],
        );

        self::assertInstanceOf(OtelLogHandler::class, $container->get(OtelLogHandler::class));
        self::assertInstanceOf(OtelLoggerFlushSubscriber::class, $container->get(OtelLoggerFlushSubscriber::class));
    }

    public function testLogExportFailsWithoutMonologBundle(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('symfony/monolog-bundle');

        $this->boot(['logs' => ['export' => ['enabled' => true]]]);
    }

    public function testLogExportCaptureCodeAttributesFlagFlowsToHandler(): void
    {
        $container = $this->boot(
            [
                'logs' => ['export' => [
                    'enabled' => true,
                    'capture_code_attributes' => true,
                ]],
            ],
            [new MonologBundle()],
        );

        $handler = $container->get(OtelLogHandler::class);
        self::assertInstanceOf(OtelLogHandler::class, $handler);

        $captureFlag = (new \ReflectionClass($handler))->getProperty('captureCodeAttributes');
        self::assertTrue($captureFlag->getValue($handler));
    }

    public function testLogExportUnprefixedAttributesFlagFlowsToHandler(): void
    {
        $container = $this->boot(
            [
                'logs' => ['export' => [
                    'enabled' => true,
                    'unprefixed_attributes' => true,
                ]],
            ],
            [new MonologBundle()],
        );

        $handler = $container->get(OtelLogHandler::class);
        self::assertInstanceOf(OtelLogHandler::class, $handler);

        $unprefixedFlag = (new \ReflectionClass($handler))->getProperty('unprefixedAttributes');
        self::assertTrue($unprefixedFlag->getValue($handler));
    }

    public function testHttpClientExcludedHostsParameter(): void
    {
        $this->boot(['traces' => ['http_client' => ['excluded_hosts' => ['collector.local']]]]);

        self::assertSame(
            ['collector.local'],
            $this->kernel->getContainer()->getParameter('open_telemetry.http_client_excluded_hosts'),
        );
    }

    public function testCacheEnabledByDefault(): void
    {
        $this->boot();

        self::assertTrue(
            $this->kernel->getContainer()->getParameter('open_telemetry.cache_enabled'),
        );
    }

    public function testCacheDisabledParameter(): void
    {
        $this->boot(['traces' => ['cache' => ['enabled' => false]]]);

        self::assertFalse(
            $this->kernel->getContainer()->getParameter('open_telemetry.cache_enabled'),
        );
    }

    public function testMetricsDisabledByDefault(): void
    {
        $container = $this->boot();

        self::assertFalse($container->has(MeterRegistry::class));
        self::assertFalse($container->has(MeterRegistryInterface::class));
        self::assertFalse($container->has(OpenTelemetryMetricsMiddleware::class));
    }

    public function testMetricsEnabledRegistersMeterRegistry(): void
    {
        $container = $this->boot(['metrics' => ['enabled' => true]]);

        self::assertInstanceOf(MeterRegistry::class, $container->get(MeterRegistry::class));
        self::assertInstanceOf(MeterRegistry::class, $container->get(MeterRegistryInterface::class));
        self::assertFalse($container->has(OpenTelemetryMetricsMiddleware::class));
    }

    public function testMessengerMetricsEnabledRegistersSubscriber(): void
    {
        $container = $this->boot([
            'metrics' => [
                'enabled' => true,
                'messenger' => ['enabled' => true],
            ],
        ]);

        self::assertInstanceOf(
            OpenTelemetryMetricsMiddleware::class,
            $container->get(OpenTelemetryMetricsMiddleware::class),
        );
    }

    public function testMessengerMiddlewareIsWiredWhenApplicationDefinesBusMiddleware(): void
    {
        $container = $this->boot([], [], [
            'messenger' => [
                'default_bus' => 'default',
                'buses' => [
                    'default' => [
                        'middleware' => [
                            NoopMessengerMiddleware::class,
                        ],
                    ],
                ],
            ],
        ]);

        $middlewareClasses = $this->messengerMiddlewareClasses($container->get('messenger.default_bus'));

        self::assertContains(NoopMessengerMiddleware::class, $middlewareClasses);
        self::assertContains(OpenTelemetryMiddleware::class, $middlewareClasses);
        self::assertContains(SendMessageMiddleware::class, $middlewareClasses);
    }

    public function testMessengerMiddlewareIsWiredOnEveryBusWhenAllBusesIsOn(): void
    {
        $container = $this->boot(['traces' => ['messenger' => ['all_buses' => true]]], [], [
            'messenger' => [
                'default_bus' => 'command.bus',
                'buses' => [
                    'command.bus' => null,
                    'event.bus' => [
                        'middleware' => [
                            NoopMessengerMiddleware::class,
                        ],
                    ],
                ],
            ],
        ]);

        self::assertSame(
            [OpenTelemetryMiddleware::class, NoopMessengerMiddleware::class, SendMessageMiddleware::class, HandleMessageMiddleware::class],
            array_values(array_intersect($this->messengerMiddlewareClasses($this->eventBus($container)), [OpenTelemetryMiddleware::class, NoopMessengerMiddleware::class, SendMessageMiddleware::class, HandleMessageMiddleware::class])),
        );
        self::assertContains(OpenTelemetryMiddleware::class, $this->messengerMiddlewareClasses($container->get('messenger.default_bus')));
    }

    public function testMessengerMiddlewareIsOnlyWiredOnDefaultBusByDefault(): void
    {
        $container = $this->boot([], [], [
            'messenger' => [
                'default_bus' => 'command.bus',
                'buses' => [
                    'command.bus' => null,
                    'event.bus' => [
                        'middleware' => [
                            NoopMessengerMiddleware::class,
                        ],
                    ],
                ],
            ],
        ]);

        self::assertNotContains(OpenTelemetryMiddleware::class, $this->messengerMiddlewareClasses($this->eventBus($container)));
        self::assertContains(OpenTelemetryMiddleware::class, $this->messengerMiddlewareClasses($container->get('messenger.default_bus')));
    }

    public function testMessengerMetricsMiddlewareIsWiredOnEveryBusWhenAllBusesIsOn(): void
    {
        $container = $this->boot([
            'metrics' => [
                'enabled' => true,
                'messenger' => ['enabled' => true, 'all_buses' => true],
            ],
        ], [], [
            'messenger' => [
                'default_bus' => 'command.bus',
                'buses' => [
                    'command.bus' => null,
                    'event.bus' => [
                        'middleware' => [
                            NoopMessengerMiddleware::class,
                        ],
                    ],
                ],
            ],
        ]);

        self::assertSame(
            [OpenTelemetryMetricsMiddleware::class, NoopMessengerMiddleware::class, SendMessageMiddleware::class, HandleMessageMiddleware::class],
            array_values(array_intersect($this->messengerMiddlewareClasses($this->eventBus($container)), [OpenTelemetryMetricsMiddleware::class, NoopMessengerMiddleware::class, SendMessageMiddleware::class, HandleMessageMiddleware::class])),
        );
        self::assertContains(OpenTelemetryMetricsMiddleware::class, $this->messengerMiddlewareClasses($container->get('messenger.default_bus')));
    }

    public function testMessengerMetricsWithoutMetricsEnabledFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('metrics.messenger.enabled');

        $this->boot([
            'metrics' => [
                'messenger' => ['enabled' => true],
            ],
        ]);
    }

    public function testDoctrineMetricsEnabledRegistersMiddleware(): void
    {
        $container = $this->boot([
            'metrics' => [
                'enabled' => true,
                'doctrine' => ['enabled' => true],
            ],
        ]);

        self::assertTrue($container->has(DoctrineMeteredMiddleware::class));
    }

    public function testDoctrineMetricsDisabledByDefault(): void
    {
        $container = $this->boot(['metrics' => ['enabled' => true]]);

        self::assertFalse($container->has(DoctrineMeteredMiddleware::class));
    }

    public function testDoctrineMetricsWithoutMetricsEnabledFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('metrics.doctrine.enabled');

        $this->boot([
            'metrics' => [
                'doctrine' => ['enabled' => true],
            ],
        ]);
    }

    public function testHttpServerMetricsDisabledByDefault(): void
    {
        $container = $this->boot(['metrics' => ['enabled' => true]]);

        self::assertFalse($container->has(OpenTelemetryMetricsSubscriber::class));
    }

    public function testHttpServerMetricsEnabledRegistersSubscriber(): void
    {
        $container = $this->boot([
            'metrics' => [
                'enabled' => true,
                'http_server' => ['enabled' => true],
            ],
        ]);

        self::assertInstanceOf(
            OpenTelemetryMetricsSubscriber::class,
            $container->get(OpenTelemetryMetricsSubscriber::class),
        );
    }

    public function testHttpServerMetricsWithoutMetricsEnabledFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('metrics.http_server.enabled');

        $this->boot([
            'metrics' => [
                'http_server' => ['enabled' => true],
            ],
        ]);
    }

    public function testHttpClientMetricsDisabledByDefault(): void
    {
        $container = $this->boot(['metrics' => ['enabled' => true]]);

        self::assertFalse($container->getParameter('open_telemetry.http_client_metrics_enabled'));
    }

    public function testHttpClientMetricsEnabledSetsParameter(): void
    {
        $container = $this->boot([
            'metrics' => [
                'enabled' => true,
                'http_client' => ['enabled' => true, 'excluded_hosts' => ['cdn.example.com']],
            ],
        ]);

        self::assertTrue($container->getParameter('open_telemetry.http_client_metrics_enabled'));
        self::assertSame(['cdn.example.com'], $container->getParameter('open_telemetry.http_client_metrics_excluded_hosts'));
    }

    public function testHttpClientMetricsWithoutMetricsEnabledFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('metrics.http_client.enabled');

        $this->boot([
            'metrics' => [
                'http_client' => ['enabled' => true],
            ],
        ]);
    }

    public function testDefaultConfigDoesNotRegisterXRayBootstrapper(): void
    {
        $container = $this->boot();

        self::assertFalse($container->has(XRayBootstrapper::class));
    }

    public function testXRayPropagatorWithoutPackageThrowsLogicException(): void
    {
        if (class_exists(\OpenTelemetry\Contrib\Aws\Xray\Propagator::class)) {
            $this->markTestSkipped('open-telemetry/contrib-aws is installed; cannot test the missing-package error path.');
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('open-telemetry/contrib-aws');

        $this->boot(['traces' => ['propagator' => 'xray']]);
    }

    public function testXRayIdGeneratorWithoutPackageThrowsLogicException(): void
    {
        if (class_exists(\OpenTelemetry\Contrib\Aws\Xray\Propagator::class)) {
            $this->markTestSkipped('open-telemetry/contrib-aws is installed; cannot test the missing-package error path.');
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('open-telemetry/contrib-aws');

        $this->boot(['traces' => ['id_generator' => 'xray']]);
    }

    public function testXRayPropagatorRegistersBootstrapper(): void
    {
        if (!class_exists(\OpenTelemetry\Contrib\Aws\Xray\Propagator::class)) {
            $this->markTestSkipped('open-telemetry/contrib-aws is required for this test.');
        }

        $container = $this->boot(['traces' => ['propagator' => 'xray']]);

        self::assertInstanceOf(XRayBootstrapper::class, $container->get(XRayBootstrapper::class));
    }

    public function testXRayW3cPlusPropagatorRegistersBootstrapper(): void
    {
        if (!class_exists(\OpenTelemetry\Contrib\Aws\Xray\Propagator::class)) {
            $this->markTestSkipped('open-telemetry/contrib-aws is required for this test.');
        }

        $container = $this->boot(['traces' => ['propagator' => 'w3c+xray']]);

        self::assertInstanceOf(XRayBootstrapper::class, $container->get(XRayBootstrapper::class));
    }

    public function testXRayIdGeneratorRegistersBootstrapper(): void
    {
        if (!class_exists(\OpenTelemetry\Contrib\Aws\Xray\Propagator::class)) {
            $this->markTestSkipped('open-telemetry/contrib-aws is required for this test.');
        }

        $container = $this->boot(['traces' => ['id_generator' => 'xray']]);

        self::assertInstanceOf(XRayBootstrapper::class, $container->get(XRayBootstrapper::class));
    }

    /**
     * BC coverage for the load() path: legacy flat `traces_enabled` should
     * still disable the subscriber via the deprecation migration layer.
     * Remove in v3.0 alongside the BC layer in Configuration::migrateLegacyKeys().
     *
     * #[Group('legacy')] + SYMFONY_DEPRECATIONS_HELPER=max[self]=0 in phpunit.dist.xml
     * lets the bridge tolerate the self-deprecation without per-test assertions.
     */
    #[Group('legacy')]
    public function testLegacyTracesDisabledRemovesSubscriber(): void
    {
        $container = $this->boot(['traces_enabled' => false]);

        self::assertFalse($container->has(OpenTelemetrySubscriber::class));
    }

    /**
     * BC coverage for the prepend() path: legacy flat `messenger_enabled`
     * should still skip the framework.messenger middleware injection.
     * Remove in v3.0 alongside the BC layer.
     */
    #[Group('legacy')]
    public function testLegacyMessengerDisabledRemovesMiddleware(): void
    {
        $container = $this->boot(['messenger_enabled' => false]);

        self::assertFalse($container->has(OpenTelemetryMiddleware::class));
    }

    /**
     * @param array<string, mixed>                                       $otelConfig
     * @param list<\Symfony\Component\HttpKernel\Bundle\BundleInterface> $extraBundles
     * @param array<string, mixed>                                       $frameworkConfig
     */
    private function boot(array $otelConfig = [], array $extraBundles = [], array $frameworkConfig = []): \Symfony\Component\DependencyInjection\ContainerInterface
    {
        $this->kernel = new OpenTelemetryTestKernel($otelConfig, $extraBundles, $frameworkConfig);
        $this->kernel->boot();

        return $this->kernel->getContainer();
    }

    private function eventBus(\Symfony\Component\DependencyInjection\ContainerInterface $container): object
    {
        $testContainer = $container->get('test.service_container');
        self::assertInstanceOf(\Symfony\Component\DependencyInjection\ContainerInterface::class, $testContainer);

        $eventBus = $testContainer->get('event.bus');
        self::assertIsObject($eventBus);

        return $eventBus;
    }

    /**
     * @return list<class-string>
     */
    private function messengerMiddlewareClasses(object $messageBus): array
    {
        $property = new \ReflectionProperty($messageBus, 'middlewareAggregate');
        $middleware = iterator_to_array($property->getValue($messageBus), false);

        return array_map(
            static fn (object $middleware): string => $middleware::class,
            $middleware,
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOwnSpanProcessorsAndSamplerAreUsed(): void
    {
        $_SERVER['OTEL_PHP_AUTOLOAD_ENABLED'] = 'true';
        $_SERVER['OTEL_TRACES_EXPORTER'] = 'none';
        Globals::reset();

        try {
            $this->boot(['traces' => ['span_processors' => [TenantSpanProcessor::class], 'sampler' => AlwaysOnSampler::class]]);

            $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('any')->startSpan();
            self::assertInstanceOf(ReadableSpanInterface::class, $span);
            self::assertSame('acme', $span->getAttribute('app.tenant'));
        } finally {
            unset($_SERVER['OTEL_PHP_AUTOLOAD_ENABLED'], $_SERVER['OTEL_TRACES_EXPORTER']);
            Globals::reset();
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPolicyServicesAreResolvedByTheCompiledContainer(): void
    {
        $_SERVER['OTEL_PHP_AUTOLOAD_ENABLED'] = 'true';
        $_SERVER['OTEL_TRACES_EXPORTER'] = 'none';
        Globals::reset();
        try {
            $container = $this->boot([
                'diagnostics' => ['token' => str_repeat('a', 32), 'capture_kernel_events' => true],
                'profiling' => ['endpoint' => 'https://profiles.example.org'],
                'traces' => ['sampling_voters' => [SpanPolicy::class], 'sampler' => AlwaysOnSampler::class, 'max_spans_per_trace' => 2],
            ]);
            $tracer = Globals::tracerProvider()->getTracer('test');
            self::assertFalse($tracer->spanBuilder('ignored')->startSpan()->isRecording());
            $span = $tracer->spanBuilder('sampled')->startSpan();
            self::assertInstanceOf(ReadableSpanInterface::class, $span);
            $services = $container->get('test.service_container');
            $services->get('open_telemetry.customization')->apply($span, new \stdClass(), 'sampled');
            self::assertSame('custom sampled', $span->getName());
            self::assertSame('test', $span->getAttribute('app.policy'));
            $span->end();
        } finally {
            unset($_SERVER['OTEL_PHP_AUTOLOAD_ENABLED'], $_SERVER['OTEL_TRACES_EXPORTER']);
            Globals::reset();
        }
    }

    public function testPoolWithEarlyExpirationWorks(): void
    {
        $container = $this->boot([], [], ['cache' => ['pools' => ['app.early' => ['adapter' => 'cache.adapter.filesystem', 'tags' => true, 'early_expiration_message_bus' => 'messenger.default_bus']]]]);
        $testContainer = $container->get('test.service_container');
        self::assertInstanceOf(\Symfony\Component\DependencyInjection\ContainerInterface::class, $testContainer);
        $pool = $testContainer->get('app.early');
        self::assertInstanceOf(CacheInterface::class, $pool);

        self::assertSame('value', $pool->get('key'.bin2hex(random_bytes(4)), static fn (): string => 'value'));
    }
}
