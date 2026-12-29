<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection;

use Doctrine\DBAL\Driver\Middleware as DoctrineMiddleware;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Transport\Serialization\StampHeaderMapperInterface;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface as RateLimiterStorageInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Traceway\OpenTelemetryBundle\Ai\ContentMiddleware;
use Traceway\OpenTelemetryBundle\Ai\ContentPolicy;
use Traceway\OpenTelemetryBundle\Baggage;
use Traceway\OpenTelemetryBundle\BaggageInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckInterface;
use Traceway\OpenTelemetryBundle\DataCollector\TraceDataCollector;
use Traceway\OpenTelemetryBundle\Diagnostics\DiagnosticsSubscriber;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbSpanBudget;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\MeteredMiddleware as DoctrineMeteredMiddleware;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\QueryDiagnostics;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableMiddleware as DoctrineTraceableMiddleware;
use Traceway\OpenTelemetryBundle\EventDispatcher\TraceableEventDispatcher;
use Traceway\OpenTelemetryBundle\EventSubscriber\ConsoleSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetryMetricsSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OtelLoggerFlushSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OtelMetricsFlushSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OtelTracesFlushSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\SchedulerSubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\InternalOperation;
use Traceway\OpenTelemetryBundle\Instrumentation\PolicySampler;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanAttributeProviderInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanCustomization;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanNameResolverInterface;
use Traceway\OpenTelemetryBundle\Mailer\MeteredTransports;
use Traceway\OpenTelemetryBundle\Mailer\TraceableMailer;
use Traceway\OpenTelemetryBundle\Mailer\TraceableTransports;
use Traceway\OpenTelemetryBundle\Messenger\DispatchContextMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\FailedMessageContext;
use Traceway\OpenTelemetryBundle\Messenger\MessagingAttributes;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMetricsMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;
use Traceway\OpenTelemetryBundle\Messenger\TraceContextHeaderMapper;
use Traceway\OpenTelemetryBundle\Messenger\WorkerMetrics;
use Traceway\OpenTelemetryBundle\Metrics\MeterRegistry;
use Traceway\OpenTelemetryBundle\Metrics\MeterRegistryInterface;
use Traceway\OpenTelemetryBundle\Metrics\MetricFlusher;
use Traceway\OpenTelemetryBundle\Metrics\MetricFlusherInterface;
use Traceway\OpenTelemetryBundle\Monolog\OtelLogHandler;
use Traceway\OpenTelemetryBundle\Monolog\TraceContextProcessor;
use Traceway\OpenTelemetryBundle\Notifier\TraceableNotifier;
use Traceway\OpenTelemetryBundle\Profiling\ProfilingServices;
use Traceway\OpenTelemetryBundle\Sdk\SdkBootstrapper;
use Traceway\OpenTelemetryBundle\Twig\OpenTelemetryTwigExtension;
use Traceway\OpenTelemetryBundle\Twig\TraceExtension;
use Traceway\OpenTelemetryBundle\Util\CurrentTrace;
use Traceway\OpenTelemetryBundle\XRay\XRayBootstrapper;

final class OpenTelemetryExtension extends Extension implements PrependExtensionInterface
{
    public function prepend(ContainerBuilder $container): void
    {
        $configs = self::withoutRuntimeFlags($container->getExtensionConfig($this->getAlias()));

        try {
            /** @var array{enabled: bool, logs: array{export: array{enabled: bool, level: string, capture_code_attributes: bool, unprefixed_attributes: bool, excluded_http_codes: list<int>, excluded_channels: list<string>}}} $config */
            $config = $this->processConfiguration(new Configuration(), $configs);
        } catch (\Symfony\Component\Config\Definition\Exception\InvalidTypeException $e) {
            if ($this->containsEnvPlaceholder($configs)) {
                throw new \LogicException('Environment placeholders are not supported for compile-time switches. Use literal values for "enabled" or a boolean environment variable for a supported "active" option.', 0, $e);
            }

            throw $e;
        }

        if ($config['enabled'] && $config['logs']['export']['enabled']) {
            if (!$container->hasExtension('monolog')) {
                throw new \LogicException('The "open_telemetry.logs.export.enabled" option requires symfony/monolog-bundle to be installed and enabled. Run "composer require symfony/monolog-bundle" or set "logs.export.enabled: false".');
            }

            $container->prependExtensionConfig('monolog', [
                'handlers' => [
                    'opentelemetry' => [
                        'type' => 'service',
                        'id' => 'open_telemetry.logs.handler',
                    ],
                ],
            ]);

            $handlerDef = new Definition(OtelLogHandler::class);
            $handlerDef->setArgument('$level', $config['logs']['export']['level']);
            $handlerDef->setArgument('$captureCodeAttributes', $config['logs']['export']['capture_code_attributes']);
            $handlerDef->setArgument('$unprefixedAttributes', $config['logs']['export']['unprefixed_attributes']);
            $handlerDef->setArgument('$excludedHttpCodes', $config['logs']['export']['excluded_http_codes']);
            $handlerDef->setArgument('$excludedChannels', $config['logs']['export']['excluded_channels']);
            $handlerDef->addTag('kernel.reset', ['method' => 'reset']);
            self::register($container, 'open_telemetry.logs.handler', $handlerDef);

            $flushDef = new Definition(OtelLoggerFlushSubscriber::class);
            $flushDef->addTag('kernel.event_subscriber');
            self::register($container, 'open_telemetry.logs.flush_subscriber', $flushDef);
        }
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        /** @var array{enabled: bool, privacy: array{redacted_fields: list<string>}, diagnostics: array{enabled:bool, token:string, max_per_minute:int, max_statements:int, capture_kernel_events:bool, capture_cache:bool, capture_ai_content:bool}, profiling: array{enabled:bool, active:bool, transport:?string, async:bool, max_in_flight:int, upload_deadline_ms:int, endpoint:string, application:string, request_rate:float, clock:string, frequency:int, max_depth:int, max_samples:int, timeout_ms:int}, legacy_messaging_system: bool, traces: array{enabled: bool, baggage: array{enabled: bool, allowed_keys: list<string>, max_entries: int, max_value_bytes: int, max_bytes: int}, propagator: string, id_generator: string, tracer_name: string, excluded_paths: list<string>, record_client_ip: bool, record_user_id: bool, captured_request_headers: list<string>, captured_response_headers: list<string>, redacted_query_parameters: list<string>, trace_url: ?string, span_processors: list<string>, max_spans_per_trace: int, sampling_voters: list<string>, sampler: ?string, flush: array{enabled: bool}, error_status_threshold: int, record_exception_min_status: int, console: array{enabled: bool, excluded_commands: list<string>, record_arguments: bool, trace_long_running_commands: bool}, http_client: array{enabled: bool, excluded_hosts: list<string>, excluded_services: list<string>, captured_request_headers: list<string>, captured_response_headers: list<string>, propagate_to: list<string>, psr18: bool, guzzle: bool}, messenger: array{enabled: bool, consumer_id: ?string, record_routing_key: bool, root_spans: bool, all_buses: bool, excluded_messages: list<string>}, lock: array{enabled: bool}, api_platform: array{enabled: bool}, workflow: array{enabled: bool}, security: array{enabled: bool}, redis: array{enabled: bool, clients: list<string>}, rate_limiter: array{enabled: bool}, notifier: array{enabled: bool}, doctrine: array{connections: list<string>, enabled: bool, active: bool, record_statements: bool|'sanitized', only_with_parent: bool, max_spans_per_trace: int, min_duration_ms: int, propagate_context: bool, max_statement_length: int, diagnostics: array{enabled: bool, repeat_threshold: int, slow_query_ms: int, max_patterns: int, max_events: int}}, cache: array{enabled: bool, active: bool, psr6: bool, redact_keys: bool, misses_are_spans: bool, excluded_pools: list<string>, only_with_parent: bool, min_duration_ms: int}, twig: array{enabled: bool, active: bool, excluded_templates: list<string>}, scheduler: array{enabled: bool}, mailer: array{enabled: bool, record_subject: bool}, ai: array{enabled: bool, record_content: bool, max_content_length: int, included_routes: list<string>, included_commands: list<string>, included_messages: list<string>, excluded_routes: list<string>, excluded_commands: list<string>, excluded_messages: list<string>, excluded_content: list<string>}, kernel: array{enabled: bool, mode: 'full'|'controller'}}, metrics: array{enabled: bool, health: bool, meter_name: string, temporality: ?string, flush: array{enabled: bool, interval: int|float|null}, messenger: array{enabled: bool, all_buses: bool, excluded_queues: list<string>, worker: bool}, doctrine: array{connections: list<string>, enabled: bool}, http_server: array{enabled: bool, excluded_paths: list<string>}, http_client: array{enabled: bool, excluded_hosts: list<string>}, ai: array{enabled: bool}, mailer: array{enabled: bool}}, logs: array{correlation: array{enabled: bool}, export: array{enabled: bool, level: string, capture_code_attributes: bool, unprefixed_attributes: bool, excluded_http_codes: list<int>, excluded_channels: list<string>}}, sdk: array{enabled: bool, autoload_enabled: bool, use_putenv: bool, resource_attributes: array<string, scalar|null>, exporter_otlp_headers: array<string, scalar|null>, outage_protection: array{enabled: bool, max_retries: int, cooldown: int}}} $config */
        $config = $this->processConfiguration($configuration, $configs);

        $container->setParameter('open_telemetry.enabled', $config['enabled']);
        $container->setParameter('open_telemetry.privacy.redacted_fields', $config['privacy']['redacted_fields']);
        $manualMetrics = $config['metrics']['enabled'];
        $manualTracing = $config['traces']['enabled'];
        if (!$config['enabled']) {
            // Keep manual services available to application code. Omit listeners and decorators altogether.
            $config['traces']['enabled'] = $config['metrics']['enabled'] = $config['sdk']['enabled'] = false;
            $config['logs']['correlation']['enabled'] = $config['logs']['export']['enabled'] = false;
            $config['diagnostics']['enabled'] = $config['profiling']['enabled'] = false;
        }

        $loader = new YamlFileLoader($container, new FileLocator(\dirname(__DIR__, 2).'/config'));
        $loader->load('services.yaml');
        if (!$config['enabled']) {
            self::remove($container, 'open_telemetry.routing.route_template_cache_warmer', \Traceway\OpenTelemetryBundle\Routing\RouteTemplateCacheWarmer::class);
        }

        // Applications' own checks get the tag the doctor collects, as docs/doctor.md promises.
        $container->registerForAutoconfiguration(CheckInterface::class)->addTag('traceway.doctor.check');

        self::register($container, 'open_telemetry.messaging.attributes', new Definition(MessagingAttributes::class, [
            $config['legacy_messaging_system'], $config['traces']['messenger']['consumer_id'], $config['traces']['messenger']['record_routing_key'],
        ]));
        $container->registerForAutoconfiguration(SpanAttributeProviderInterface::class)->addTag('traceway.span_attributes');
        $container->registerForAutoconfiguration(SpanNameResolverInterface::class)->addTag('traceway.span_name');
        self::register($container, 'open_telemetry.customization', new Definition(SpanCustomization::class, [
            new TaggedIteratorArgument('traceway.span_attributes'),
            new TaggedIteratorArgument('traceway.span_name'),
        ]));
        foreach (['http_server.subscriber', 'console.subscriber', 'messenger.middleware'] as $id) {
            $container->getDefinition('open_telemetry.'.$id)->setArgument('$customization', new Reference('open_telemetry.customization'));
        }
        if ($config['metrics']['enabled'] && $config['metrics']['health']) {
            $container->setParameter('open_telemetry.health_meter', $config['metrics']['meter_name']);
        }
        $sdk = $config['sdk'];

        $traces = $config['traces'];
        $tracingEnabled = $traces['enabled'];
        $tracerName = $traces['tracer_name'];
        $baggage = $traces['baggage'];
        $container->setParameter('open_telemetry.baggage.enabled', $tracingEnabled && $baggage['enabled']);
        self::register($container, 'open_telemetry.baggage', new Definition(Baggage::class, [
            $manualTracing && $baggage['enabled'] ? array_values(array_unique($baggage['allowed_keys'])) : [],
            $baggage['max_entries'], $baggage['max_value_bytes'], $baggage['max_bytes'],
        ]));
        $container->setAlias(BaggageInterface::class, 'open_telemetry.baggage');

        $container->getDefinition('open_telemetry.tracing')
            ->setArgument('$tracerName', $tracerName);

        $httpClientEnabled = $tracingEnabled && $traces['http_client']['enabled'] && $this->isHttpClientAvailable();
        $container->setParameter('open_telemetry.http_client.psr18_enabled', $tracingEnabled && $traces['http_client']['enabled'] && $traces['http_client']['psr18'] && interface_exists(\Psr\Http\Client\ClientInterface::class));
        $container->setParameter('open_telemetry.http_client.guzzle_enabled', $tracingEnabled && $traces['http_client']['enabled'] && $traces['http_client']['guzzle'] && class_exists(\GuzzleHttp\Client::class));
        $messengerTracingEnabled = $tracingEnabled && $traces['messenger']['enabled'];
        $container->setParameter('open_telemetry.http_client_enabled', $httpClientEnabled);
        $container->setParameter('open_telemetry.tracer_name', $tracerName);

        $container->setParameter('open_telemetry.traces.enabled', $tracingEnabled);
        $container->setParameter('open_telemetry.traces.propagator', $traces['propagator']);
        $container->setParameter('open_telemetry.traces.id_generator', $traces['id_generator']);
        $container->setParameter('open_telemetry.traces.messenger.enabled', $messengerTracingEnabled);
        $container->setParameter('open_telemetry.traces.messenger.all_buses', $traces['messenger']['all_buses']);
        $container->setParameter('open_telemetry.metrics.enabled', $config['metrics']['enabled']);
        $container->setParameter('open_telemetry.metrics.messenger.all_buses', $config['metrics']['messenger']['all_buses']);
        $container->setParameter('open_telemetry.metrics.temporality', $config['metrics']['temporality']);
        $container->setParameter('open_telemetry.logs.export.enabled', $config['logs']['export']['enabled']);

        /** @var string[] $httpExcludedHosts */
        $httpExcludedHosts = $traces['http_client']['excluded_hosts'];
        $container->setParameter('open_telemetry.http_client_excluded_hosts', $httpExcludedHosts);
        $container->setParameter('open_telemetry.http_client.excluded_services', array_values(array_unique($traces['http_client']['excluded_services'])));

        if ($sdk['enabled']) {
            $container->setParameter('open_telemetry.sdk.config', $sdk);
        }

        if ($tracingEnabled) {
            $container->getDefinition('open_telemetry.http_server.subscriber')
                ->setArgument('$tracerName', $tracerName)
                ->setArgument('$excludedPaths', $traces['excluded_paths'])
                ->setArgument('$recordClientIp', $traces['record_client_ip'])
                ->setArgument('$errorStatusThreshold', $traces['error_status_threshold'])
                ->setArgument('$recordExceptionMinStatus', $traces['record_exception_min_status'])
                ->setArgument('$capturedRequestHeaders', $traces['captured_request_headers'])
                ->setArgument('$capturedResponseHeaders', $traces['captured_response_headers']);
            if ($baggage['enabled']) {
                $container->getDefinition('open_telemetry.http_server.subscriber')->setArgument('$baggage', new Reference('open_telemetry.baggage'));
            }
        } else {
            self::remove($container, 'open_telemetry.http_server.subscriber', OpenTelemetrySubscriber::class);
        }

        if (!$tracingEnabled || !$traces['flush']['enabled']) {
            self::remove($container, 'open_telemetry.traces.flush_subscriber', OtelTracesFlushSubscriber::class);
        } elseif (!$config['logs']['export']['enabled']) {
            $container->getDefinition('open_telemetry.traces.flush_subscriber')
                ->setArgument('$exceptionLogs', new Definition(OtelLoggerFlushSubscriber::class));
        }

        $container->setParameter('open_telemetry.traces.record_user_id', $tracingEnabled && $traces['record_user_id']);
        $container->setParameter('open_telemetry.http_client.captured_request_headers', $traces['http_client']['captured_request_headers']);
        $container->setParameter('open_telemetry.http_client.captured_response_headers', $traces['http_client']['captured_response_headers']);
        $container->setParameter('open_telemetry.http_client.propagate_to', $traces['http_client']['propagate_to']);
        $container->setParameter('open_telemetry.traces.redacted_query_parameters', $traces['redacted_query_parameters']);

        if ($manualTracing) {
            self::register($container, 'open_telemetry.current_trace', new Definition(CurrentTrace::class, [$traces['trace_url']]));

            if ($this->isTwigAvailable()) {
                self::register($container, 'open_telemetry.twig.trace_extension', (new Definition(TraceExtension::class, [new Reference('open_telemetry.current_trace')]))->addTag('twig.extension'));
            }
        }

        if ($tracingEnabled) {
            // The profiler collects this service only when enabled.
            self::register($container, 'open_telemetry.data_collector', (new Definition(TraceDataCollector::class, [new Reference('open_telemetry.current_trace')]))->addTag('data_collector', ['id' => 'open_telemetry', 'template' => TraceDataCollector::getTemplate()]));
        }

        if ($tracingEnabled && $traces['console']['enabled']) {
            $container->getDefinition('open_telemetry.console.subscriber')
                ->setArgument('$tracerName', $tracerName)
                ->setArgument('$excludedCommands', $this->resolveExcludedCommands($traces['console']))
                ->setArgument('$recordArguments', $traces['console']['record_arguments']);
        } else {
            self::remove($container, 'open_telemetry.console.subscriber', ConsoleSubscriber::class);
        }

        $schedulerEnabled = $tracingEnabled && $traces['scheduler']['enabled'] && $this->isSchedulerAvailable();

        $workerMetrics = $config['metrics']['enabled'] && $config['metrics']['messenger']['enabled'] && $config['metrics']['messenger']['worker'] && $this->isMessengerAvailable();
        if ($messengerTracingEnabled && $this->isMessengerAvailable()) {
            $container->getDefinition('open_telemetry.messenger.middleware')
                ->setArgument('$tracerName', $tracerName)
                ->setArgument('$rootSpans', $traces['messenger']['root_spans'])
                ->setArgument('$excludeScheduledMessages', $schedulerEnabled)
                ->setArgument('$excludedMessages', array_values(array_unique($traces['messenger']['excluded_messages'])));
            if ($baggage['enabled']) {
                $container->getDefinition('open_telemetry.messenger.middleware')->setArgument('$baggage', new Reference('open_telemetry.baggage'));
            }
            self::register($container, 'open_telemetry.messenger.dispatch_context_middleware', new Definition(DispatchContextMiddleware::class));

            self::register($container, 'open_telemetry.messenger.failed_message_context', (new Definition(FailedMessageContext::class))->addTag('kernel.event_subscriber'));
        } else {
            self::remove($container, 'open_telemetry.messenger.middleware', OpenTelemetryMiddleware::class);
        }

        if (($messengerTracingEnabled || $workerMetrics) && interface_exists(StampHeaderMapperInterface::class)) {
            self::register($container, 'open_telemetry.messenger.trace_context_header_mapper', (new Definition(TraceContextHeaderMapper::class, [$workerMetrics, $messengerTracingEnabled]))->addTag('messenger.stamp_header_mapper'));
        }

        if ($schedulerEnabled) {
            $schedulerDef = new Definition(SchedulerSubscriber::class);
            $schedulerDef->setArgument('$tracerName', $tracerName);
            $schedulerDef->addTag('kernel.event_subscriber');
            $schedulerDef->addTag('kernel.reset', ['method' => 'reset']);
            self::register($container, 'open_telemetry.scheduler.subscriber', $schedulerDef);
        }

        $container->setParameter('open_telemetry.traces.redis.enabled', $tracingEnabled && $traces['redis']['enabled']);
        $container->setParameter('open_telemetry.traces.redis.clients', $traces['redis']['clients']);
        if ($tracingEnabled && $traces['api_platform']['enabled'] && class_exists(\ApiPlatform\Metadata\Operation::class)) {
            $container->register('open_telemetry.api_platform.subscriber', \Traceway\OpenTelemetryBundle\EventSubscriber\ApiPlatformSubscriber::class)
                ->addTag('kernel.event_subscriber');
        }
        if ($tracingEnabled && $traces['workflow']['enabled'] && class_exists(\Symfony\Component\Workflow\Event\CompletedEvent::class)) {
            $container->register('open_telemetry.workflow.subscriber', \Traceway\OpenTelemetryBundle\EventSubscriber\WorkflowSubscriber::class)
                ->addTag('kernel.event_subscriber');
        }
        if ($tracingEnabled && $traces['security']['enabled'] && class_exists(\Symfony\Component\Security\Http\Event\LoginSuccessEvent::class)) {
            $container->register('open_telemetry.security.subscriber', \Traceway\OpenTelemetryBundle\EventSubscriber\SecuritySubscriber::class)
                ->addTag('kernel.event_subscriber');
        }

        $rateLimiter = $tracingEnabled && $traces['rate_limiter']['enabled'] && interface_exists(RateLimiterStorageInterface::class);
        $notifier = $tracingEnabled && $traces['notifier']['enabled'] && interface_exists(NotifierInterface::class);
        $container->setParameter('open_telemetry.traces.rate_limiter.enabled', $rateLimiter);
        $container->setParameter('open_telemetry.traces.notifier.enabled', $notifier);
        if ($rateLimiter || $notifier) {
            $container->register('open_telemetry.internal_operation', InternalOperation::class)
                ->setArguments([$tracerName])
                ->addTag('kernel.reset', ['method' => 'reset']);
        }
        if ($notifier) {
            // Leave the native notifier and its separate admin recipient provider intact.
            $container->register('open_telemetry.notifier', TraceableNotifier::class)
                ->setDecoratedService(NotifierInterface::class, null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE)
                ->setArguments([new Reference('.inner'), new Reference('open_telemetry.internal_operation')]);
        }

        $container->setParameter('open_telemetry.traces.lock.enabled', $tracingEnabled && $traces['lock']['enabled'] && class_exists(\Symfony\Component\Lock\LockFactory::class));
        $container->setParameter('open_telemetry.traces.doctrine.enabled', $tracingEnabled && $traces['doctrine']['enabled'] && $this->isDoctrineAvailable());

        if ($tracingEnabled && $traces['doctrine']['enabled'] && $this->isDoctrineAvailable()) {
            $definition = new Definition(DoctrineTraceableMiddleware::class);
            $definition->setArgument('$active', $traces['doctrine']['active']);
            $definition->setArgument('$switch', new Reference(InstrumentationSwitchInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
            $definition->setArgument('$tracerName', $tracerName);
            $definition->setArgument('$recordStatements', false !== $traces['doctrine']['record_statements']);
            $definition->setArgument('$sanitizeStatements', 'sanitized' === $traces['doctrine']['record_statements']);
            $definition->setArgument('$onlyWithParent', $traces['doctrine']['only_with_parent']);
            $definition->setArgument('$minDurationMs', $traces['doctrine']['min_duration_ms']);
            $definition->setArgument('$propagateContext', $traces['doctrine']['propagate_context']);
            $definition->setArgument('$maxStatementLength', $traces['doctrine']['max_statement_length']);
            $queries = $traces['doctrine']['diagnostics'];
            if ($queries['enabled']) {
                self::register($container, 'open_telemetry.doctrine.query_diagnostics', new Definition(QueryDiagnostics::class, [
                    $queries['repeat_threshold'], $queries['slow_query_ms'], $queries['max_patterns'], $queries['max_events'],
                ]));
                $definition->setArgument('$diagnostics', new Reference('open_telemetry.doctrine.query_diagnostics'));
            }
            if ($traces['doctrine']['max_spans_per_trace'] > 0) {
                // DoctrineBundle makes one copy of the middleware per connection; the cap is per trace.
                self::register($container, 'open_telemetry.doctrine.span_budget', new Definition(DbSpanBudget::class, [$traces['doctrine']['max_spans_per_trace']]));
                $definition->setArgument('$spanBudget', new Reference('open_telemetry.doctrine.span_budget'));
            }
            self::tagDoctrineMiddleware($definition, $traces['doctrine']['connections']);
            self::register($container, 'open_telemetry.doctrine.tracing_middleware', $definition);
        }

        $cacheEnabled = $tracingEnabled && $traces['cache']['enabled'] && $this->isCacheAvailable();
        foreach (['active', 'psr6', 'redact_keys', 'misses_are_spans'] as $option) {
            $container->setParameter('open_telemetry.cache_'.$option, $traces['cache'][$option]);
        }
        $container->setParameter('open_telemetry.cache_enabled', $cacheEnabled);
        /** @var string[] $cacheExcludedPools */
        $cacheExcludedPools = $traces['cache']['excluded_pools'];
        $container->setParameter('open_telemetry.cache_excluded_pools', $cacheExcludedPools);
        $container->setParameter('open_telemetry.cache_only_with_parent', $traces['cache']['only_with_parent']);
        $container->setParameter('open_telemetry.cache_min_duration_ms', $traces['cache']['min_duration_ms']);

        if ($tracingEnabled && $traces['twig']['enabled'] && $this->isTwigAvailable()) {
            /** @var string[] $twigExcluded */
            $twigExcluded = $traces['twig']['excluded_templates'];
            $twigExtDef = new Definition(OpenTelemetryTwigExtension::class);
            $twigExtDef->setArgument('$active', $traces['twig']['active']);
            $twigExtDef->setArgument('$switch', new Reference(InstrumentationSwitchInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE));
            $twigExtDef->setArgument('$tracerName', $tracerName);
            $twigExtDef->setArgument('$excludedTemplates', $twigExcluded);
            $twigExtDef->addTag('twig.extension');
            $twigExtDef->addTag('kernel.reset', ['method' => 'reset']);
            self::register($container, 'open_telemetry.twig.extension', $twigExtDef);
        }

        $container->setParameter('open_telemetry.ai', [
            'traces' => $tracingEnabled && $traces['ai']['enabled'],
            'metrics' => $config['metrics']['enabled'] && $config['metrics']['ai']['enabled'],
            'meter_name' => $config['metrics']['meter_name'],
            'record_content' => $traces['ai']['record_content'],
            'excluded_content' => $traces['ai']['excluded_content'],
            'max_content_length' => $traces['ai']['max_content_length'],
        ]);

        $diagnostics = $config['diagnostics'];
        $ai = $traces['ai'];
        $selective = [] !== $ai['included_routes'] || [] !== $ai['included_commands'] || [] !== $ai['included_messages'];
        if ($tracingEnabled && $ai['enabled']
            && ($ai['record_content'] || ($diagnostics['enabled'] && $diagnostics['capture_ai_content']))
            && ($selective || [] !== $ai['excluded_routes'] || [] !== $ai['excluded_commands'] || [] !== $ai['excluded_messages'])) {
            $policy = new Definition(ContentPolicy::class, [
                new Reference('request_stack', ContainerInterface::NULL_ON_INVALID_REFERENCE),
                $ai['excluded_routes'], $ai['excluded_commands'],
                $ai['included_routes'], $ai['included_commands'], [] !== $ai['included_messages'],
            ]);
            if ([] !== $ai['excluded_commands'] || [] !== $ai['included_commands']) {
                $policy->addTag('kernel.event_subscriber');
            }
            self::register($container, 'open_telemetry.ai.content_policy', $policy);
            if (($selective || [] !== $ai['excluded_messages']) && $this->isMessengerAvailable()) {
                self::register($container, 'open_telemetry.ai.content_middleware', new Definition(ContentMiddleware::class, [$ai['excluded_messages'], $ai['included_messages'], $selective]));
                $container->setParameter('open_telemetry.ai.all_buses', true);
            }
        }

        $profiling = $config['profiling'];
        if ($tracingEnabled && ($diagnostics['enabled'] || $profiling['enabled'])) {
            $subscriber = new Definition(DiagnosticsSubscriber::class, [
                '%kernel.cache_dir%', $diagnostics, $profiling, $ai['excluded_content'],
            ]);
            if ($profiling['enabled']) {
                ProfilingServices::register($container, $subscriber, $profiling);
            }
            $subscriber->addTag('kernel.event_subscriber');
            $subscriber->addTag('kernel.reset', ['method' => 'reset']);
            self::register($container, 'open_telemetry.diagnostics', $subscriber);
        }

        if ($tracingEnabled && ($traces['kernel']['enabled'] || ($diagnostics['enabled'] && $diagnostics['capture_kernel_events']))) {
            // Priority 1 places it inside the profiler's debug.event_dispatcher (priority 0), which keeps seeing every listener.
            $kernelDef = new Definition(TraceableEventDispatcher::class);
            $kernelDef->setDecoratedService('event_dispatcher', null, 1, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
            $kernelDef->setArgument('$mode', $traces['kernel']['mode']);
            $kernelDef->setArgument('$captureKernelEvents', $diagnostics['enabled'] && $diagnostics['capture_kernel_events']);
            $kernelDef->setArgument('$onDemandOnly', !$traces['kernel']['enabled']);
            $kernelDef->setArgument('$dispatcher', new Reference('.inner'));
            $kernelDef->setArgument('$tracerName', $tracerName);
            $kernelDef->setArgument('$errorStatusThreshold', $traces['error_status_threshold']);
            $kernelDef->addTag('kernel.reset', ['method' => 'reset']);
            self::register($container, 'open_telemetry.kernel.event_dispatcher', $kernelDef);
        }

        if ($tracingEnabled && $traces['mailer']['enabled'] && $this->isMailerAvailable()) {
            $mailerDef = new Definition(TraceableMailer::class);
            $mailerDef->setDecoratedService('mailer.mailer', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
            $mailerDef->setArgument('$decorated', new Reference('.inner'));
            $mailerDef->setArgument('$tracerName', $tracerName);
            $mailerDef->setArgument('$recordSubject', $traces['mailer']['record_subject']);
            $mailerDef->addTag('kernel.reset', ['method' => 'reset']);
            self::register($container, 'open_telemetry.mailer.traceable_mailer', $mailerDef);

            $transportsDef = new Definition(TraceableTransports::class);
            $transportsDef->setDecoratedService('mailer.transports', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
            $transportsDef->setArgument('$decorated', new Reference('.inner'));
            $transportsDef->setArgument('$tracerName', $tracerName);
            $transportsDef->addTag('kernel.reset', ['method' => 'reset']);
            self::register($container, 'open_telemetry.mailer.traceable_transports', $transportsDef);
        }

        $container->setParameter('open_telemetry.logs.correlation.enabled', $config['logs']['correlation']['enabled'] && $this->isMonologAvailable());

        if ($config['logs']['correlation']['enabled'] && $this->isMonologAvailable()) {
            $monologDef = new Definition(TraceContextProcessor::class);
            $monologDef->addTag('monolog.processor');
            self::register($container, 'open_telemetry.logs.trace_context_processor', $monologDef);
        }

        $propagator = $config['traces']['propagator'];
        $idGenerator = $config['traces']['id_generator'];

        // Resolved with the SDK, not at boot, so a processor can use any service.
        $spanProcessors = new IteratorArgument(array_map(static fn (string $id): Reference => new Reference($id), $traces['span_processors']));
        $sampler = null === $traces['sampler'] ? null : new Reference($traces['sampler']);
        if (null !== $sampler) {
            $container->setParameter('open_telemetry.traces.own_sampler', true);
        }

        if ($tracingEnabled && (0 < $traces['max_spans_per_trace'] || [] !== $traces['sampling_voters'])) {
            $voters = new IteratorArgument(array_map(static fn (string $id): Reference => new Reference($id), $traces['sampling_voters']));
            self::register($container, 'open_telemetry.sampler', new Definition(PolicySampler::class, [$sampler, $voters, $traces['max_spans_per_trace']]));
            $sampler = new Reference('open_telemetry.sampler');
        }

        if ($config['enabled'] && ('w3c' !== $propagator || 'default' !== $idGenerator)) {
            if (!$this->isXRayAvailable()) {
                throw new \LogicException('X-Ray support requires "open-telemetry/contrib-aws". Run "composer require open-telemetry/contrib-aws".');
            }
            $xrayDef = new Definition(XRayBootstrapper::class);
            $xrayDef->setArgument('$propagator', $propagator);
            $xrayDef->setArgument('$idGenerator', $idGenerator);
            $xrayDef->setArgument('$spanProcessors', $spanProcessors);
            $xrayDef->setArgument('$sampler', $sampler);
            $xrayDef->setPublic(true);
            self::register($container, 'open_telemetry.xray.bootstrapper', $xrayDef);
        }

        if ($config['enabled'] && 'default' === $idGenerator && ([] !== $traces['span_processors'] || null !== $sampler)) {
            $bootstrapper = new Definition(SdkBootstrapper::class, [$spanProcessors, $sampler]);
            $bootstrapper->setPublic(true);
            self::register($container, 'open_telemetry.sdk.bootstrapper', $bootstrapper);
        }

        $metrics = $config['metrics'];
        $meterName = $metrics['meter_name'];

        if ($manualMetrics) {
            $container->getDefinition('open_telemetry.metrics.registry')
                ->setArgument('$meterName', $meterName);
        } else {
            self::remove($container, 'open_telemetry.metrics.registry', MeterRegistry::class, MeterRegistryInterface::class);
        }

        if ($manualMetrics && $metrics['flush']['enabled']) {
            $container->getDefinition('open_telemetry.metrics.flusher')
                ->setArgument('$intervalSeconds', $metrics['flush']['interval']);
        } else {
            self::remove($container, 'open_telemetry.metrics.flusher', MetricFlusher::class, MetricFlusherInterface::class);
        }
        if (!$metrics['enabled'] || !$metrics['flush']['enabled']) {
            self::remove($container, 'open_telemetry.metrics.flush_subscriber', OtelMetricsFlushSubscriber::class);
        }

        if ($metrics['enabled'] && $metrics['messenger']['enabled'] && $this->isMessengerAvailable()) {
            $container->getDefinition('open_telemetry.messenger.metrics_middleware')
                ->setArgument('$meterName', $meterName)
                ->setArgument('$excludedQueues', $metrics['messenger']['excluded_queues']);
            if ($workerMetrics) {
                self::register($container, 'open_telemetry.messenger.worker_metrics', (new Definition(WorkerMetrics::class, [$meterName, $metrics['messenger']['excluded_queues']]))
                    ->addTag('kernel.event_subscriber'));
                $container->getDefinition('open_telemetry.messenger.metrics_middleware')
                    ->setArgument('$worker', new Reference('open_telemetry.messenger.worker_metrics'));
            }
        } else {
            self::remove($container, 'open_telemetry.messenger.metrics_middleware', OpenTelemetryMetricsMiddleware::class);
        }

        if ($metrics['enabled'] && $metrics['doctrine']['enabled'] && $this->isDoctrineAvailable()) {
            $definition = new Definition(DoctrineMeteredMiddleware::class);
            $definition->setArgument('$meterName', $meterName);
            self::tagDoctrineMiddleware($definition, $metrics['doctrine']['connections']);
            self::register($container, 'open_telemetry.doctrine.metrics_middleware', $definition);
        }

        if ($metrics['enabled'] && $metrics['http_server']['enabled']) {
            $container->getDefinition('open_telemetry.http_server.metrics_subscriber')
                ->setArgument('$meterName', $meterName)
                ->setArgument('$excludedPaths', $metrics['http_server']['excluded_paths'])
                ->setArgument('$errorStatusThreshold', $traces['error_status_threshold']);
        } else {
            self::remove($container, 'open_telemetry.http_server.metrics_subscriber', OpenTelemetryMetricsSubscriber::class);
        }

        $httpClientMetricsEnabled = $metrics['enabled'] && $metrics['http_client']['enabled'] && $this->isHttpClientAvailable();
        $container->setParameter('open_telemetry.http_client_metrics_enabled', $httpClientMetricsEnabled);
        $container->setParameter('open_telemetry.metrics_meter_name', $meterName);
        $container->setParameter('open_telemetry.http_client_metrics_excluded_hosts', $metrics['http_client']['excluded_hosts']);

        if ($metrics['enabled'] && $metrics['mailer']['enabled'] && $this->isMailerAvailable()) {
            // Priority 8 places this decorator INSIDE TraceableTransports (priority 0).
            // In Symfony decoration, higher priority = deeper nesting (see DecoratorServicePass).
            // Recording inside the active trace span scope enables SDK exemplar linkage.
            $meteredTransportsDef = new Definition(MeteredTransports::class);
            $meteredTransportsDef->setDecoratedService('mailer.transports', null, 8, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
            $meteredTransportsDef->setArgument('$decorated', new Reference('.inner'));
            $meteredTransportsDef->setArgument('$meterName', $meterName);
            $meteredTransportsDef->addTag('kernel.reset', ['method' => 'reset']);
            self::register($container, 'open_telemetry.mailer.metered_transports', $meteredTransportsDef);
        }

        foreach (['messenger.middleware', 'messenger.metrics_middleware', 'scheduler.subscriber', 'mailer.traceable_mailer', 'mailer.traceable_transports', 'mailer.metered_transports'] as $name) {
            if ($container->hasDefinition('open_telemetry.'.$name)) {
                $container->getDefinition('open_telemetry.'.$name)->setArgument('$messaging', new Reference('open_telemetry.messaging.attributes'));
            }
        }
    }

    /**
     * Registers a service under its bundle-alias id, with the pre-4.1 class-name id as a private alias.
     */
    private static function register(ContainerBuilder $container, string $id, Definition $definition): void
    {
        $container->setDefinition($id, $definition);

        $class = $definition->getClass();
        if (null !== $class) {
            $container->setAlias($class, $id);
        }
    }

    private static function remove(ContainerBuilder $container, string $id, string ...$aliases): void
    {
        $container->removeDefinition($id);
        foreach ($aliases as $alias) {
            $container->removeAlias($alias);
        }
    }

    /**
     * The built-in long-running commands are always unioned in, so setting excluded_commands extends the defaults.
     *
     * @param array{enabled: bool, excluded_commands: list<string>, record_arguments: bool, trace_long_running_commands: bool} $console
     *
     * @return list<string>
     */
    private function resolveExcludedCommands(array $console): array
    {
        if ($console['trace_long_running_commands']) {
            return array_values(array_unique($console['excluded_commands']));
        }

        return array_values(array_unique([...$console['excluded_commands'], ...ConsoleSubscriber::LONG_RUNNING_COMMANDS]));
    }

    /**
     * Symfony 8.2 allows a non-array value at the root of an extension.
     * During prepend(), runtime flags are still raw environment placeholders.
     * They do not affect Monolog wiring. Symfony validates them in load().
     *
     * @param array<mixed> $configs
     *
     * @return array<mixed>
     */
    private static function withoutRuntimeFlags(array $configs): array
    {
        foreach ($configs as $index => $values) {
            if (!\is_array($values)) {
                continue;
            }
            if (\is_array($values['profiling'] ?? null)) {
                unset($values['profiling']['active']);
            }
            if (\is_array($values['traces'] ?? null)) {
                foreach (['cache', 'doctrine', 'twig'] as $integration) {
                    if (\is_array($values['traces'][$integration] ?? null)) {
                        unset($values['traces'][$integration]['active']);
                    }
                }
            }
            $configs[$index] = $values;
        }

        return $configs;
    }

    private function containsEnvPlaceholder(mixed $value): bool
    {
        if (\is_string($value)) {
            return 1 === preg_match('/%env\([^)]*\)%/', $value);
        }

        if (\is_array($value)) {
            foreach ($value as $item) {
                if ($this->containsEnvPlaceholder($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isMessengerAvailable(): bool
    {
        return interface_exists(MiddlewareInterface::class);
    }

    private function isHttpClientAvailable(): bool
    {
        return interface_exists(HttpClientInterface::class);
    }

    /** @param list<string> $connections */
    private static function tagDoctrineMiddleware(Definition $definition, array $connections): void
    {
        if ([] === $connections) {
            $definition->addTag('doctrine.middleware');

            return;
        }
        foreach (array_unique($connections) as $connection) {
            $definition->addTag('doctrine.middleware', ['connection' => $connection]);
        }
    }

    private function isDoctrineAvailable(): bool
    {
        return interface_exists(DoctrineMiddleware::class);
    }

    private function isCacheAvailable(): bool
    {
        return interface_exists(\Symfony\Contracts\Cache\CacheInterface::class);
    }

    private function isTwigAvailable(): bool
    {
        return class_exists(\Twig\Environment::class);
    }

    private function isMonologAvailable(): bool
    {
        return class_exists(\Monolog\Logger::class);
    }

    private function isSchedulerAvailable(): bool
    {
        return interface_exists(\Symfony\Component\Scheduler\ScheduleProviderInterface::class);
    }

    private function isMailerAvailable(): bool
    {
        return interface_exists(MailerInterface::class);
    }

    private function isXRayAvailable(): bool
    {
        return class_exists(\OpenTelemetry\Contrib\Aws\Xray\Propagator::class);
    }
}
