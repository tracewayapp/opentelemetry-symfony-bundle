<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection;

use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Traceway\OpenTelemetryBundle\Ai\OperationPattern;
use Traceway\OpenTelemetryBundle\Baggage;

final class Configuration implements ConfigurationInterface
{
    /**
     * Map of legacy v1.x flat keys to their v2.0 nested location.
     * Tuple: [signal-group, subsystem-or-null, leaf-key].
     *
     * @var array<string, array{string, string|null, string}>
     */
    private const LEGACY_MAP = [
        'traces_enabled' => ['traces', null,          'enabled'],
        'tracer_name' => ['traces', null,          'tracer_name'],
        'excluded_paths' => ['traces', null,          'excluded_paths'],
        'record_client_ip' => ['traces', null,          'record_client_ip'],
        'error_status_threshold' => ['traces', null,          'error_status_threshold'],
        'console_enabled' => ['traces', 'console',     'enabled'],
        'console_excluded_commands' => ['traces', 'console',     'excluded_commands'],
        'http_client_enabled' => ['traces', 'http_client', 'enabled'],
        'http_client_excluded_hosts' => ['traces', 'http_client', 'excluded_hosts'],
        'messenger_enabled' => ['traces', 'messenger',   'enabled'],
        'messenger_root_spans' => ['traces', 'messenger',   'root_spans'],
        'doctrine_enabled' => ['traces', 'doctrine',    'enabled'],
        'doctrine_record_statements' => ['traces', 'doctrine',    'record_statements'],
        'cache_enabled' => ['traces', 'cache',       'enabled'],
        'cache_excluded_pools' => ['traces', 'cache',       'excluded_pools'],
        'twig_enabled' => ['traces', 'twig',        'enabled'],
        'twig_excluded_templates' => ['traces', 'twig',        'excluded_templates'],
        'scheduler_enabled' => ['traces', 'scheduler',   'enabled'],
        'mailer_enabled' => ['traces', 'mailer',      'enabled'],
        'mailer_record_subject' => ['traces', 'mailer',      'record_subject'],
        'monolog_enabled' => ['logs',   'correlation', 'enabled'],
        'log_export_enabled' => ['logs',   'export',      'enabled'],
        'log_export_level' => ['logs',   'export',      'level'],
        'log_export_capture_code_attributes' => ['logs',   'export',      'capture_code_attributes'],
        'log_export_unprefixed_attributes' => ['logs',   'export',      'unprefixed_attributes'],
    ];

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('open_telemetry');

        $treeBuilder->getRootNode()
            ->beforeNormalization()
                ->ifArray()
                ->then(static function (array $config): array {
                    /** @var array<array-key, mixed> $config */
                    return self::migrateLegacyKeys($config);
                })
            ->end()
            ->children()
                ->booleanNode('enabled')
                    ->info('Register automatic instrumentation and configure the SDK. Set a literal value before compiling the container.')
                    ->defaultTrue()
                ->end()
                ->arrayNode('privacy')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($this->namesNode('redacted_fields', 'Additional case-insensitive field names to mask in telemetry.'))
                    ->end()
                ->end()
                ->arrayNode('diagnostics')
                    ->canBeEnabled()
                    ->validate()
                        ->ifTrue(static fn (array $options): bool => $options['enabled'] && (!\is_string($options['token']) || (\strlen($options['token']) < 32 && !str_starts_with($options['token'], '%env('))))
                        ->thenInvalid('Set diagnostics.token to a secret of at least 32 bytes.')
                    ->end()
                    ->children()
                        ->scalarNode('token')->defaultValue('')->end()
                        ->integerNode('max_per_minute')->min(1)->max(600)->defaultValue(5)->end()
                        ->integerNode('max_statements')->min(0)->max(100)->defaultValue(0)->end()
                        ->booleanNode('capture_kernel_events')->defaultFalse()->end()
                        ->booleanNode('capture_cache')->defaultFalse()->end()
                        ->booleanNode('capture_ai_content')->defaultFalse()->end()
                    ->end()
                ->end()
                ->arrayNode('profiling')
                    ->canBeEnabled()
                    ->validate()
                        ->ifTrue(static fn (array $options): bool => $options['enabled'] && null === $options['transport'] && (!\is_string($options['endpoint']) || '' === $options['endpoint']))
                        ->thenInvalid('Set profiling.endpoint to the Pyroscope base URL or choose a profiling.transport service.')
                    ->end()
                    ->children()
                        ->booleanNode('active')->info('Allow profiling at runtime, including diagnostic requests.')->defaultTrue()->end()
                        ->scalarNode('transport')
                            ->info('Service ID of a custom profile transport. The default transport uploads to Pyroscope.')
                            ->defaultNull()
                            ->validate()
                                ->ifTrue(static fn (mixed $id): bool => null !== $id && (!\is_string($id) || '' === trim($id)))
                                ->thenInvalid('Set profiling.transport to a non-empty service ID.')
                            ->end()
                        ->end()
                        ->scalarNode('endpoint')->defaultValue('')->end()
                        ->booleanNode('async')->info('Send profiles with cURL multi and a bounded upload window.')->defaultFalse()->end()
                        ->integerNode('max_in_flight')->min(1)->max(16)->defaultValue(4)->end()
                        ->integerNode('upload_deadline_ms')->min(1)->max(100)->defaultValue(5)->end()
                        ->scalarNode('application')->defaultValue('symfony')->end()
                        ->floatNode('request_rate')->min(0)->max(1)->defaultValue(0.0)->end()
                        ->enumNode('clock')->values(['wall', 'cpu'])->defaultValue('wall')->end()
                        ->integerNode('frequency')->min(1)->max(500)->defaultValue(50)->end()
                        ->integerNode('max_depth')->min(1)->max(512)->defaultValue(128)->end()
                        ->integerNode('max_samples')->min(1)->max(10000)->defaultValue(1000)->end()
                        ->integerNode('timeout_ms')->min(1)->max(1000)->defaultValue(100)->end()
                    ->end()
                ->end()
                ->booleanNode('legacy_messaging_system')->defaultFalse()->end()
                ->append($this->buildTracesNode())
                ->append($this->buildMetricsNode())
                ->append($this->buildLogsNode())
                ->append($this->buildSdkNode())
            ->end()
        ;

        return $treeBuilder;
    }

    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<array-key, mixed>
     */
    private static function migrateLegacyKeys(array $config): array
    {
        foreach (self::LEGACY_MAP as $oldKey => [$group, $subsystem, $newKey]) {
            if (!\array_key_exists($oldKey, $config)) {
                continue;
            }

            $newPath = null === $subsystem
                ? \sprintf('%s.%s', $group, $newKey)
                : \sprintf('%s.%s.%s', $group, $subsystem, $newKey);

            $nested = $config[$group] ?? null;
            $hasNested = false;
            if (\is_array($nested)) {
                if (null === $subsystem) {
                    $hasNested = \array_key_exists($newKey, $nested);
                } else {
                    $sub = $nested[$subsystem] ?? null;
                    $hasNested = \is_array($sub) && \array_key_exists($newKey, $sub);
                }
            }

            if ($hasNested) {
                throw new InvalidConfigurationException(\sprintf('Cannot set both legacy "open_telemetry.%s" and nested "open_telemetry.%s" in the same configuration block. Use the nested form only.', $oldKey, $newPath));
            }

            trigger_deprecation(
                'traceway/opentelemetry-symfony',
                '2.0',
                'Configuring "open_telemetry.%s" is deprecated, use "open_telemetry.%s" instead. The legacy key will be removed in v5.0.',
                $oldKey,
                $newPath,
            );

            $value = $config[$oldKey];
            if (!isset($config[$group]) || !\is_array($config[$group])) {
                $config[$group] = [];
            }
            if (null === $subsystem) {
                $config[$group][$newKey] = $value;
            } else {
                if (!isset($config[$group][$subsystem]) || !\is_array($config[$group][$subsystem])) {
                    $config[$group][$subsystem] = [];
                }
                $config[$group][$subsystem][$newKey] = $value;
            }
            unset($config[$oldKey]);
        }

        return $config;
    }

    private function buildTracesNode(): ArrayNodeDefinition
    {
        $builder = new TreeBuilder('traces');
        /** @var ArrayNodeDefinition $node */
        $node = $builder->getRootNode();

        $node
            ->info('OpenTelemetry tracing configuration.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Master switch for all trace instrumentation, including HTTP request tracing. When false, no trace subsystem is wired regardless of the per-subsystem toggles (console, http_client, messenger, doctrine, cache, twig, scheduler, mailer) below.')
                    ->defaultTrue()
                ->end()
                ->scalarNode('propagator')
                    ->info('Context propagation format. "w3c" uses traceparent/tracestate headers. "xray" uses X-Amzn-Trace-Id (requires open-telemetry/contrib-aws). "w3c+xray" injects and extracts both.')
                    ->defaultValue('w3c')
                    ->validate()
                        ->ifNotInArray(['w3c', 'xray', 'w3c+xray'])
                        ->thenInvalid('Invalid propagator "%s". Valid values: w3c, xray, w3c+xray.')
                    ->end()
                ->end()
                ->scalarNode('id_generator')
                    ->info('Trace ID generation format. "default" uses random hex. "xray" uses epoch-prefixed X-Ray format (requires open-telemetry/contrib-aws). When "xray", the bundle builds and registers a TracerProvider using OTEL_* env vars plus the X-Ray ID generator.')
                    ->defaultValue('default')
                    ->validate()
                        ->ifNotInArray(['default', 'xray'])
                        ->thenInvalid('Invalid id_generator "%s". Valid values: default, xray.')
                    ->end()
                ->end()
                ->scalarNode('tracer_name')
                    ->info('Instrumentation library name reported to the OTel backend.')
                    ->defaultValue('opentelemetry-symfony')
                    ->cannotBeEmpty()
                ->end()
                ->arrayNode('excluded_paths')
                    ->info('URL path prefixes to exclude from tracing (e.g. /health, /_profiler).')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                    ->beforeNormalization()
                        ->ifArray()
                        ->then(static function (array $paths): array {
                            $normalized = [];
                            foreach ($paths as $p) {
                                if (!\is_scalar($p)) {
                                    continue;
                                }
                                $p = (string) $p;
                                if ('' === trim($p)) {
                                    continue;
                                }
                                $normalized[] = str_starts_with($p, '/') ? $p : '/'.$p;
                            }

                            return $normalized;
                        })
                    ->end()
                ->end()
                ->booleanNode('record_client_ip')
                    ->info('Record the client IP address on spans. Disable for GDPR compliance.')
                    ->defaultTrue()
                ->end()
                ->booleanNode('record_user_id')
                    ->info('Record the authenticated user\'s identifier as "user.id" on the request span. Requires symfony/security-bundle. Off by default because identifiers are often e-mail addresses.')
                    ->defaultFalse()
                ->end()
                ->append($this->namesNode('captured_request_headers', 'Request headers to record on the request span as http.request.header.<name>. Credentials (Authorization, Cookie…) are recorded as "REDACTED".'))
                ->append($this->namesNode('captured_response_headers', 'Response headers to record on the request span as http.response.header.<name>.'))
                ->append($this->namesNode('redacted_query_parameters', 'Query parameters whose value is replaced by "REDACTED" in url.full and url.query, whatever their case, on top of the signatures and credentials the conventions list.'))
                ->scalarNode('trace_url')
                    ->info('Where your backend shows a trace, with {traceId} for its id. Used by the web profiler and the trace_url() Twig function.')
                    ->example('https://traces.example.com/trace/{traceId}')
                    ->defaultNull()
                    ->validate()
                        ->ifTrue(static fn (mixed $url): bool => null !== $url && (!\is_string($url) || !str_contains($url, '{traceId}') || 1 !== preg_match('#^https?://#i', $url)))
                        ->thenInvalid('traces.trace_url must be an http(s) URL containing "{traceId}", got %s.')
                    ->end()
                ->end()
                ->append($this->namesNode('span_processors', 'Ids of your own OpenTelemetry\\SDK\\Trace\\SpanProcessorInterface services, run in this order before spans are exported.'))
                ->integerNode('max_spans_per_trace')->min(0)->defaultValue(0)->end()
                ->append($this->namesNode('sampling_voters', 'Service IDs of root sampling voters, in priority order.'))
                ->arrayNode('baggage')
                    ->info('Limit W3C baggage to selected non-sensitive values. Sending baggage over HTTP also requires traces.http_client.propagate_to.')
                    ->canBeEnabled()
                    ->children()
                        ->arrayNode('allowed_keys')
                            ->info('Allowed keys in priority order. An empty list drops all baggage.')
                            ->scalarPrototype()
                                ->validate()->ifTrue(static fn (mixed $value): bool => !Baggage::validKey($value))->thenInvalid('Baggage keys must start with a letter and contain up to 64 letters, digits, dots, hyphens or underscores.')->end()
                            ->end()
                            ->validate()->ifTrue(static fn (array $values): bool => \count($values) > 64)->thenInvalid('Configure at most 64 baggage keys.')->end()
                            ->defaultValue([])
                        ->end()
                        ->integerNode('max_entries')->min(1)->max(64)->defaultValue(16)->end()
                        ->integerNode('max_value_bytes')->min(1)->max(8192)->defaultValue(256)->end()
                        ->integerNode('max_bytes')->min(1)->max(8192)->defaultValue(2048)->end()
                    ->end()
                ->end()
                ->scalarNode('sampler')
                    ->info('Id of your own OpenTelemetry\\SDK\\Trace\\SamplerInterface service, instead of the one OTEL_TRACES_SAMPLER names.')
                    ->defaultNull()
                ->end()
                ->arrayNode('flush')
                    ->info('Export finished spans once the response is sent or a command ends, and when a Messenger worker becomes idle. The SDK otherwise exports from whichever span ends next once its batch delay has passed, which in a worker runtime makes a later request wait for the export.')
                    ->canBeDisabled()
                ->end()
                ->integerNode('error_status_threshold')
                    ->info('HTTP status codes >= this value are marked as errors when no exception was thrown. Minimum 500: OTel forbids Error status for 4xx on server spans.')
                    ->defaultValue(500)
                    ->min(500)
                    ->max(599)
                ->end()
                ->integerNode('record_exception_min_status')
                    ->info('Skip recordException() for HttpExceptionInterface exceptions whose status code is below this value (e.g. 500 drops the exception event for 404 bot probes). Non-HTTP exceptions are always recorded; span status is unaffected. 0 (default) records every exception.')
                    ->defaultValue(0)
                    ->validate()
                        ->ifTrue(static fn (int $v): bool => 0 !== $v && ($v < 100 || $v > 599))
                        ->thenInvalid('record_exception_min_status must be 0 (record everything) or an HTTP status code between 100 and 599, got %s.')
                    ->end()
                ->end()
                ->arrayNode('console')
                    ->info('Instrument Symfony Console: auto-create spans for console commands.')
                    ->canBeDisabled()
                    ->children()
                        ->arrayNode('excluded_commands')
                            ->info('Console command names to exclude from tracing (e.g. cache:clear, assets:install). Always merged with the built-in long-running list (messenger:consume, messenger:consume-messages), so setting this key extends the defaults instead of replacing them; pre-3.5.0 it replaced them, silently re-enabling worker tracing. Use trace_long_running_commands to trace those too.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->booleanNode('record_arguments')
                            ->info('Record argument and option values in process.command_args. By default only the command and the names of its options are recorded, since values can hold passwords and tokens.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('trace_long_running_commands')
                            ->info('Trace the built-in long-running worker commands (messenger:consume, messenger:consume-messages) instead of excluding them. Their console span stays open for the whole process, so every message and poll query lands in one unbounded trace; per-message tracing is handled by the Messenger middleware.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('http_client')
                    ->info('Instrument outgoing HTTP: CLIENT spans with context propagation for Symfony HttpClient, PSR-18 clients and Guzzle.')
                    ->canBeDisabled()
                    ->children()
                        ->arrayNode('excluded_hosts')
                            ->info('Hostnames to exclude from outgoing HTTP client tracing (e.g. your OTLP collector). The OTLP endpoint is auto-excluded. Applies to Symfony HttpClient, PSR-18 and Guzzle alike.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('excluded_services')
                            ->info('Service ids the bundle leaves undecorated: no tracing decorator on a Symfony HttpClient, no PSR-18 decorator, no traced handler stack on a Guzzle client (and so no Guzzle or PSR-18 metrics, which ride on those). An escape hatch for one service that misbehaves when wrapped, without turning a whole client family off.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->append($this->namesNode('captured_request_headers', 'Request headers to record on CLIENT spans as http.request.header.<name>. Credentials (Authorization, Cookie…) are recorded as "REDACTED".'))
                        ->append($this->namesNode('captured_response_headers', 'Response headers to record on CLIENT spans as http.response.header.<name>.'))
                        ->append($this->namesNode('propagate_to', 'Hosts that receive trace headers. A leading dot includes subdomains, as in ".example.com". Empty allows all hosts for trace headers. Managed baggage requires an explicit host.'))
                        ->booleanNode('psr18')
                            ->info('Decorate PSR-18 client services whose class implements only Psr\\Http\\Client\\ClientInterface (and ResetInterface). Clients with more interfaces are left alone, since the decorator would hide them: Symfony\'s Psr18Client and php-http adapters wrap a transport traced already, and Guzzle is covered by the guzzle option.')
                            ->defaultTrue()
                        ->end()
                        ->booleanNode('guzzle')
                            ->info('Give every GuzzleHttp\\Client service without an explicit handler a handler stack carrying the tracing middleware, and register the middleware as a service to push onto stacks you build yourself. One span, and with metrics.http_client one measurement, per attempt with http.request.resend_count across redirects and retries.')
                            ->defaultTrue()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('messenger')
                    ->info('Instrument Symfony Messenger: auto-create spans for dispatched and consumed messages.')
                    ->canBeDisabled()
                    ->children()
                        ->scalarNode('consumer_id')->defaultNull()->end()
                        ->booleanNode('record_routing_key')->defaultFalse()->end()
                        ->booleanNode('root_spans')
                            ->info('Create root spans for consumed messages instead of linking to the dispatching trace. Useful for task-oriented backends (e.g. Traceway, Sentry).')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('all_buses')
                            ->info('Add the tracing middleware to every message bus, not only the default one. It goes before send_message/handle_message, or last when the bus has neither; a bus that lists it in its own middleware config keeps it where it is.')
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('excluded_messages')
                            ->info('Message classes (FQCN; parent classes and interfaces match too) to skip on both dispatch and consume. With doctrine.only_with_parent the handler\'s queries have no parent and stay untraced as well, so one noisy batch job can be removed from tracing without touching the rest.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('api_platform')
                    ->info('Enrich request spans with API Platform operation and resource metadata.')
                    ->canBeEnabled()
                ->end()
                ->arrayNode('workflow')
                    ->info('Add completed Symfony workflow transitions to the current span.')
                    ->canBeEnabled()
                ->end()
                ->arrayNode('security')
                    ->info('Record login outcomes, logout and impersonation events without user or token data.')
                    ->canBeEnabled()
                ->end()
                ->arrayNode('redis')
                    ->info('Trace Redis commands under the current span without collecting keys or values.')
                    ->canBeEnabled()
                    ->children()
                        ->append($this->namesNode('clients', 'Service IDs to instrument. An empty list includes all supported Redis clients.'))
                    ->end()
                ->end()
                ->arrayNode('rate_limiter')
                    ->info('Trace rate limiter decisions or storage operations under an active span without recording limiter keys.')
                    ->canBeEnabled()
                ->end()
                ->arrayNode('notifier')
                    ->info('Trace NotifierInterface::send() under an active span without collecting recipients or message content.')
                    ->canBeEnabled()
                ->end()
                ->arrayNode('lock')
                    ->info('Trace lock acquisition under an active span without collecting resource names.')
                    ->canBeEnabled()
                ->end()
                ->arrayNode('doctrine')
                    ->info('Instrument Doctrine DBAL: auto-create CLIENT spans for database queries. Supports doctrine/dbal ^3.6 and ^4.0.')
                    ->canBeDisabled()
                    ->children()
                        ->booleanNode('active')->info('Allow tracing at runtime. Accepts a boolean environment variable.')->defaultTrue()->end()
                        ->append($this->namesNode('connections', 'DoctrineBundle connection names to instrument. An empty list includes all connections.'))
                        ->arrayNode('diagnostics')
                            ->info('Count repeated and slow statements on the main span without exporting SQL text.')
                            ->canBeEnabled()
                            ->children()
                                ->integerNode('repeat_threshold')->min(2)->defaultValue(5)->end()
                                ->integerNode('slow_query_ms')->min(1)->defaultValue(100)->end()
                                ->integerNode('max_patterns')->min(1)->max(1024)->defaultValue(64)->end()
                                ->integerNode('max_events')->min(0)->max(128)->defaultValue(16)->end()
                            ->end()
                        ->end()
                        ->enumNode('record_statements')
                            ->info('Record SQL as db.query.text on spans. Off by default per DB semconv (raw query()/exec() SQL may contain literals). "sanitized" replaces string and number literals with "?" and drops comments; true records the SQL as it was sent.')
                            ->values([false, true, 'sanitized'])
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('only_with_parent')
                            ->info('Only create DB spans when an active parent span exists. Suppresses orphan root spans from untraced contexts, e.g. the doctrine Messenger transport poll loop (BEGIN/SELECT/COMMIT every idle poll). Mirrors requireParentSpan from OTel JS instrumentations. Set false to restore pre-3.4.1 behavior (DB spans even without an active parent).')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('min_duration_ms')
                            ->info('Shortest statement, in milliseconds, that gets a span of its own; 0 = every statement. Failed ones always do. The request, command or message span carries traceway.db.query.count and traceway.db.query.duration for all of them either way.')
                            ->min(0)
                            ->defaultValue(0)
                        ->end()
                        ->booleanNode('propagate_context')
                            ->info('Append the trace context to every statement as a comment, in the format of SQL commenter, so the logs and tools of the database can name the trace. Makes the text of each statement unique, which costs MySQL, Oracle and SQL Server their cached plans.')
                            ->defaultFalse()
                        ->end()
                        ->integerNode('max_statement_length')
                            ->info('Longest statement recorded with record_statements, in bytes; longer ones are cut, after their literals were masked. 0 = no limit. A bulk INSERT or a long IN list is otherwise megabytes on one span.')
                            ->min(0)
                            ->defaultValue(16384)
                        ->end()
                        ->integerNode('max_spans_per_trace')
                            ->info('Cap on DB spans recorded under one trace; 0 = unlimited. Once a trace has used its budget, further statements run untraced and the active parent span gets a traceway.db.spans_dropped attribute with the count. Protects against batch loops that emit thousands of single-row statements per request or message.')
                            ->min(0)
                            ->defaultValue(0)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('cache')
                    ->info('Instrument Symfony Cache: auto-create INTERNAL spans for cache get/delete operations.')
                    ->canBeDisabled()
                    ->children()
                        ->booleanNode('active')->info('Allow tracing at runtime. Accepts a boolean environment variable.')->defaultTrue()->end()
                        ->booleanNode('psr6')->defaultFalse()->end()
                        ->booleanNode('redact_keys')->defaultTrue()->end()
                        ->booleanNode('misses_are_spans')->defaultFalse()->end()
                        ->arrayNode('excluded_pools')
                            ->info('Cache pool service IDs to exclude from tracing (e.g. cache.system, cache.validator).')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->booleanNode('only_with_parent')
                            ->info('Only create cache spans when an active parent span exists, so that a worker polling its schedule in a cache exports nothing.')
                            ->defaultTrue()
                        ->end()
                        ->integerNode('min_duration_ms')
                            ->info('Shortest operation, in milliseconds, that gets a span of its own; 0 = every one. Failed ones always do. The request, command or message span carries traceway.cache.hits and traceway.cache.misses either way.')
                            ->min(0)
                            ->defaultValue(0)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('twig')
                    ->info('Instrument Twig: auto-create INTERNAL spans for template rendering.')
                    ->canBeDisabled()
                    ->children()
                        ->booleanNode('active')->info('Allow tracing at runtime. Accepts a boolean environment variable.')->defaultTrue()->end()
                        ->arrayNode('excluded_templates')
                            ->info('Template name prefixes to exclude from tracing (e.g. @WebProfiler/, @Debug/).')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('scheduler')
                    ->info('Instrument Symfony Scheduler: emit a CONSUMER span per scheduled-task run with trigger metadata. Requires symfony/scheduler. When enabled, the Messenger middleware auto-skips envelopes carrying Symfony\'s ScheduledStamp so the richer scheduler span owns the work unit without duplicate producer/consumer spans.')
                    ->canBeDisabled()
                ->end()
                ->arrayNode('ai')
                    ->info('Instrument Symfony AI: a CLIENT span per model call with model, token usage and finish reason, and INTERNAL spans for agents and the tools they call, in the GenAI conventions. Requires symfony/ai-bundle 1.0.')
                    ->canBeDisabled()
                    ->children()
                        ->booleanNode('record_content')
                            ->info('Record prompts, answers, tool arguments and tool results. Free text can contain personal data.')
                            ->defaultFalse()
                        ->end()
                        ->append($this->operationPatterns('included_routes', 'Route names eligible for AI content capture.'))
                        ->append($this->operationPatterns('included_commands', 'Command names eligible for AI content capture.'))
                        ->append($this->operationPatterns('included_messages', 'Message classes or interfaces eligible for AI content capture.'))
                        ->append($this->operationPatterns('excluded_routes', 'Route names for which AI content must stay private, including during diagnostics.'))
                        ->append($this->operationPatterns('excluded_commands', 'Console commands for which AI content must stay private.'))
                        ->append($this->operationPatterns('excluded_messages', 'Messenger message classes or interfaces for which AI content must stay private.'))
                        ->arrayNode('excluded_content')
                            ->info('Skip these AI fields even when diagnostic capture is authorized.')
                            ->enumPrototype()->values(['system_instructions', 'input_messages', 'output_messages', 'tool_arguments', 'tool_results', 'reasoning'])->end()
                            ->defaultValue([])
                        ->end()
                        ->integerNode('max_content_length')
                            ->info('Longest text recorded with record_content, in bytes; longer ones are cut.')
                            ->min(1)
                            ->defaultValue(4096)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('kernel')
                    ->info('Trace the controller alone or include HTTP kernel events.')
                    ->canBeEnabled()
                    ->children()
                        ->enumNode('mode')->values(['full', 'controller'])->defaultValue('full')->end()
                    ->end()
                ->end()
                ->arrayNode('mailer')
                    ->info('Instrument Symfony Mailer: PRODUCER span around MailerInterface::send and CLIENT span around the transport send.')
                    ->canBeDisabled()
                    ->children()
                        ->booleanNode('record_subject')
                            ->info('Record the email subject as the "email.subject" attribute on the PRODUCER span. Off by default because subjects can contain personal data.')
                            ->defaultFalse()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function buildMetricsNode(): ArrayNodeDefinition
    {
        $builder = new TreeBuilder('metrics');
        /** @var ArrayNodeDefinition $node */
        $node = $builder->getRootNode();

        $node
            ->info('OpenTelemetry metrics configuration. Off by default. The master switch registers the MeterRegistry service for manual instrumentation; each subsystem below has its own toggle.')
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('enabled')
                    ->info('Master switch. Registers the MeterRegistry service. Must be true for any subsystem metric to be emitted.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('health')->defaultFalse()->end()
                ->scalarNode('meter_name')
                    ->info('Instrumentation library name reported with emitted metrics. Shared across all built-in metric subscribers.')
                    ->defaultValue('opentelemetry-symfony')
                    ->cannotBeEmpty()
                ->end()
                ->enumNode('temporality')
                    ->info('Sets OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE at boot, unless the environment already sets it. "auto" picks delta where PHP rebuilds the SDK for every request (PHP-FPM, CGI, mod_php, LiteSpeed, the built-in server, FrankenPHP outside worker mode) and leaves the SDK default elsewhere. Unset changes nothing. The backend must accept delta or convert it.')
                    ->values([null, 'auto', 'delta', 'cumulative', 'lowmemory'])
                    ->defaultNull()
                ->end()
                ->arrayNode('flush')
                    ->info('Export accumulated measurements from the application lifecycle: kernel and console termination, and every iteration of a Messenger worker loop. Required in worker runtimes (FrankenPHP, RoadRunner, Swoole), where the SDK shutdown hook that normally exports metrics is only reached when the worker is recycled. Costs nothing under PHP-FPM: the first flush in a process is skipped, leaving the export to the shutdown hook exactly as before.')
                    ->canBeDisabled()
                    // Symfony 6.4 rejects an explicit null even though it is the default of this float node.
                    ->beforeNormalization()
                        ->ifArray()
                        ->then(static function (array $flush): array {
                            if (null === ($flush['interval'] ?? null)) {
                                unset($flush['interval']);
                            }

                            return $flush;
                        })
                    ->end()
                    ->children()
                        ->floatNode('interval')
                            ->info('Minimum seconds between exports. Every export ships the whole cumulative state, so a shorter interval multiplies volume without carrying more information; skipping one loses nothing, since the next export carries the totals. 0 exports on every hook. Left unset it follows OTEL_METRIC_EXPORT_INTERVAL, or the SDK\'s default for it — the cadence a periodic reader would have used.')
                            ->defaultNull()
                            ->min(0)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('messenger')
                    ->info('Emit messaging.process.duration (histogram) and messaging.client.consumed.messages (counter) on the consume path. Requires metrics.enabled and symfony/messenger.')
                    ->canBeEnabled()
                    ->children()
                        ->booleanNode('worker')
                            ->info('Measure queue time, active consumers, messages in flight, failures, retries, failure transport deliveries and PHP worker memory.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('all_buses')
                            ->info('Add the metrics middleware to every message bus, not only the default one. It goes before send_message/handle_message, or last when the bus has neither; a bus that lists it in its own middleware config keeps it where it is.')
                            ->defaultFalse()
                        ->end()
                        ->arrayNode('excluded_queues')
                            ->info('Receiver names to skip when emitting messenger metrics.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('doctrine')
                    ->info('Emit db.client.operation.duration (histogram) for every DBAL query, exec, prepared statement execution and transaction control. Requires metrics.enabled and doctrine/dbal.')
                    ->canBeEnabled()
                    ->children()
                        ->append($this->namesNode('connections', 'DoctrineBundle connection names to instrument. An empty list includes all connections.'))
                    ->end()
                ->end()
                ->arrayNode('http_server')
                    ->info('Emit http.server.request.duration (histogram), http.server.active_requests (up/down counter), http.server.request.body.size and http.server.response.body.size (histograms). Requires metrics.enabled.')
                    ->canBeEnabled()
                    ->children()
                        ->arrayNode('excluded_paths')
                            ->info('URL path prefixes to skip when emitting HTTP server metrics (e.g. /health, /_profiler).')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                            ->beforeNormalization()
                                ->ifArray()
                                ->then(static function (array $paths): array {
                                    $normalized = [];
                                    foreach ($paths as $p) {
                                        if (!\is_scalar($p)) {
                                            continue;
                                        }
                                        $p = (string) $p;
                                        if ('' === trim($p)) {
                                            continue;
                                        }
                                        $normalized[] = str_starts_with($p, '/') ? $p : '/'.$p;
                                    }

                                    return $normalized;
                                })
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('http_client')
                    ->info('Emit http.client.request.duration (histogram), http.client.request.body.size and http.client.response.body.size (histograms) on outgoing requests. Requires metrics.enabled and symfony/http-client.')
                    ->canBeEnabled()
                    ->children()
                        ->arrayNode('excluded_hosts')
                            ->info('Hostnames to skip when emitting HTTP client metrics. The OTLP endpoint is auto-excluded.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('ai')
                    ->info('Emit the gen_ai.client.* token counters and histograms, and the durations of model calls, agents and tools. Requires metrics.enabled and symfony/ai-bundle.')
                    ->canBeEnabled()
                ->end()
                ->arrayNode('mailer')
                    ->info('Emit messaging.client.operation.duration (histogram) and messaging.client.sent.messages (counter) on outbound transport sends. Requires metrics.enabled and symfony/mailer.')
                    ->canBeEnabled()
                ->end()
            ->end()
            ->validate()
                ->ifTrue(static function (array $c): bool {
                    $messenger = \is_array($c['messenger'] ?? null) ? $c['messenger'] : [];

                    return true === ($messenger['enabled'] ?? false) && true !== ($c['enabled'] ?? false);
                })
                ->thenInvalid('"open_telemetry.metrics.messenger.enabled" requires "open_telemetry.metrics.enabled" to be true.')
            ->end()
            ->validate()
                ->ifTrue(static function (array $c): bool {
                    $doctrine = \is_array($c['doctrine'] ?? null) ? $c['doctrine'] : [];

                    return true === ($doctrine['enabled'] ?? false) && true !== ($c['enabled'] ?? false);
                })
                ->thenInvalid('"open_telemetry.metrics.doctrine.enabled" requires "open_telemetry.metrics.enabled" to be true.')
            ->end()
            ->validate()
                ->ifTrue(static function (array $c): bool {
                    $httpServer = \is_array($c['http_server'] ?? null) ? $c['http_server'] : [];

                    return true === ($httpServer['enabled'] ?? false) && true !== ($c['enabled'] ?? false);
                })
                ->thenInvalid('"open_telemetry.metrics.http_server.enabled" requires "open_telemetry.metrics.enabled" to be true.')
            ->end()
            ->validate()
                ->ifTrue(static function (array $c): bool {
                    $httpClient = \is_array($c['http_client'] ?? null) ? $c['http_client'] : [];

                    return true === ($httpClient['enabled'] ?? false) && true !== ($c['enabled'] ?? false);
                })
                ->thenInvalid('"open_telemetry.metrics.http_client.enabled" requires "open_telemetry.metrics.enabled" to be true.')
            ->end()
            ->validate()
                ->ifTrue(static function (array $c): bool {
                    $ai = \is_array($c['ai'] ?? null) ? $c['ai'] : [];

                    return true === ($ai['enabled'] ?? false) && true !== ($c['enabled'] ?? false);
                })
                ->thenInvalid('"open_telemetry.metrics.ai.enabled" requires "open_telemetry.metrics.enabled" to be true.')
            ->end()
            ->validate()
                ->ifTrue(static function (array $c): bool {
                    $mailer = \is_array($c['mailer'] ?? null) ? $c['mailer'] : [];

                    return true === ($mailer['enabled'] ?? false) && true !== ($c['enabled'] ?? false);
                })
                ->thenInvalid('"open_telemetry.metrics.mailer.enabled" requires "open_telemetry.metrics.enabled" to be true.')
            ->end()
        ;

        return $node;
    }

    private function buildLogsNode(): ArrayNodeDefinition
    {
        $builder = new TreeBuilder('logs');
        /** @var ArrayNodeDefinition $node */
        $node = $builder->getRootNode();

        $node
            ->info('OpenTelemetry log configuration.')
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('correlation')
                    ->info('Monolog log-trace correlation: inject trace_id and span_id into log records.')
                    ->canBeDisabled()
                ->end()
                ->arrayNode('export')
                    ->info('Native OpenTelemetry log export via the OTel Logs API. Requires a configured OTel LoggerProvider (e.g. via OTEL_LOGS_EXPORTER env var) and symfony/monolog-bundle.')
                    ->canBeEnabled()
                    ->children()
                        ->enumNode('level')
                            ->info('Minimum Monolog level to export via OTel.')
                            ->values(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])
                            ->defaultValue('debug')
                        ->end()
                        ->booleanNode('capture_code_attributes')
                            ->info('Resolve OTel code.file.path / code.line.number / code.function.name via debug_backtrace when Monolog\'s IntrospectionProcessor is not installed. Has a small per-log cost; prefer adding IntrospectionProcessor instead.')
                            ->defaultFalse()
                        ->end()
                        ->booleanNode('unprefixed_attributes')
                            ->info('Emit Monolog context and extra fields as flat OTel attributes instead of under "monolog.context.*" / "monolog.extra.*". Matches the cross-ecosystem shape (Java/Python/.NET/JS all emit user fields flat).')
                            ->defaultTrue()
                        ->end()
                        ->arrayNode('excluded_channels')
                            ->info('Monolog channel names to drop instead of exporting (e.g. deprecation, php). Useful to keep framework diagnostics out of your log storage; monolog-bundle\'s own "channels" key on the opentelemetry handler offers the same for inclusive/exclusive rules.')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                        ->end()
                        ->arrayNode('excluded_http_codes')
                            ->info('HTTP status codes to exclude from log export: records whose context exception is an HttpExceptionInterface with one of these codes (e.g. 404 bot probes) are dropped instead of exported. Mirrors monolog-bundle\'s excluded_http_codes.')
                            ->integerPrototype()
                                ->min(100)
                                ->max(599)
                            ->end()
                            ->defaultValue([])
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function buildSdkNode(): ArrayNodeDefinition
    {
        $builder = new TreeBuilder('sdk');
        /** @var ArrayNodeDefinition $node */
        $node = $builder->getRootNode();

        $node
            ->info('It can be used to configure OpenTelemetry SDK variables easier and adds support for Symfony Secrets. It sets environment variables during bundle boot method to ensure they are set on a compiled container.')
            ->addDefaultsIfNotSet()
            ->canBeEnabled()
            ->children()
                ->booleanNode('autoload_enabled')
                    ->info('If `true` OTEL_PHP_AUTOLOAD_ENABLED will be set automatically and load `_autoload.php`, if and only if Configuration::getBoolean(Variables::OTEL_PHP_AUTOLOAD_ENABLED) returns false to avoid duplicate initialization. It defaults to `false`.')
                    ->defaultFalse()
                ->end()
                ->booleanNode('use_putenv')
                    ->info('If `true` environment variables set by the SDK section will also use putenv(). Otherwise, only $_SERVER and $_ENV is used. Beware that putenv() is not thread safe, that\'s why it\'s not enabled by default.')
                    ->defaultFalse()
                ->end()
                ->arrayNode('resource_attributes')
                    ->info('Merged/replaced key and value pairs with existing OTEL_RESOURCE_ATTRIBUTES variable. It defaults to an empty array.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
                ->arrayNode('outage_protection')
                    ->info('Limit what an unreachable OTLP/HTTP collector costs. The SDK retries every export three times, each up to OTEL_EXPORTER_OTLP_TIMEOUT (10 s), which holds a PHP worker for 40 s per request. With this enabled, a failed export pauses all exports for "cooldown" seconds, across PHP processes; telemetry produced meanwhile is dropped. Lower OTEL_EXPORTER_OTLP_TIMEOUT as well to shorten the attempts that remain.')
                    ->canBeEnabled()
                    ->children()
                        ->integerNode('max_retries')
                            ->info('Retries per export before the pause starts.')
                            ->min(0)
                            ->defaultValue(0)
                        ->end()
                        ->integerNode('cooldown')
                            ->info('Seconds without exports after one failed.')
                            ->min(1)
                            ->defaultValue(30)
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('exporter_otlp_headers')
                    ->info('Merged/replaced key and value pairs with existing OTEL_EXPORTER_OTLP_HEADERS variable. It defaults to an empty array.')
                    ->useAttributeAsKey('name')
                    ->normalizeKeys(false)
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                ->end()
            ->end()
        ;

        return $node;
    }

    private function operationPatterns(string $name, string $info): ArrayNodeDefinition
    {
        $node = $this->namesNode($name, $info.' Use * for a wildcard. Exclusions always take precedence.');
        $node->validate()->ifTrue(static function (array $patterns): bool {
            foreach ($patterns as $pattern) {
                if (!OperationPattern::valid($pattern)) {
                    return true;
                }
            }

            return false;
        })->thenInvalid('Use exact names or * wildcards, up to 255 bytes. Whitespace, **, ?, [ and ] are invalid.')->end();

        return $node;
    }

    private function namesNode(string $name, string $info): ArrayNodeDefinition
    {
        $builder = new TreeBuilder($name);
        /** @var ArrayNodeDefinition $node */
        $node = $builder->getRootNode();
        $node
            ->info($info)
            ->scalarPrototype()
                ->cannotBeEmpty()
                ->validate()->ifTrue(static fn (mixed $value): bool => !\is_string($value) || '' === trim($value))->thenInvalid('Expected a non-empty name as a string.')->end()
            ->end()
            ->defaultValue([])
        ;

        return $node;
    }
}
