# Configuration Reference

Once you've [installed the bundle][install], you can start tracing without
creating a configuration file. Use `config/packages/open_telemetry.yaml` to
change how the bundle instruments your application. Set
[environment variables][env] to tell the SDK where to send the data.

This example keeps health checks out of traces, hides client addresses and
records HTTP exception events only for status codes of 500 or higher.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        excluded_paths: ['/health']
        record_client_ip: false
        record_exception_min_status: 500
```

Merge the examples below under a single `open_telemetry` key. To inspect the
options available in your installed version and the values Symfony resolved,
run these commands in your project directory.

```console
$ php bin/console config:dump-reference open_telemetry
$ php bin/console debug:config open_telemetry
```

Review the output for sensitive values before sharing it. Use literal values
for switches that determine which services Symfony registers. You can use
`%env(...)%` for runtime values such as exporter credentials.

## Disabling Automatic Instrumentation

Use a literal `false` to remove the automatic subscribers, client
decorators and middleware when Symfony compiles the container.

```yaml
# config/packages/test/open_telemetry.yaml
open_telemetry:
    enabled: false
```

Rebuild the cache and restart long-running workers after a change. Manual
tracing and any configured manual metrics services remain available to
application code. The bundle skips its SDK setup. Composer can still load
the SDK independently if you set `OTEL_PHP_AUTOLOAD_ENABLED=true`.

## Runtime Switches

In 4.5, keep an integration installed with `enabled` and set `active` to
control whether it runs. This lets you use the same compiled container
for deployments with different settings.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        cache:
            active: '%env(bool:TRACE_CACHE)%'
        doctrine:
            active: '%env(bool:TRACE_DBAL)%'
        twig:
            active: '%env(bool:TRACE_TWIG)%'
```

Define all three variables as `1` or `0`, or omit the options you don't
need. Each `active` option defaults to `true`. Symfony resolves it when
the service is created. Restart persistent workers after changing the
environment. An inactive integration skips its tracing work, including
query diagnostics and cache totals. Independent metrics remain enabled
if configured. A service removed with `enabled: false` stays absent.

For per-operation decisions within one worker, see the
[4.5 example](4.5.md#change-tracing-within-a-worker). You can also
[turn profiling on or off](profiling.md) with `profiling.active`.

## Find an Option

| Task | Section |
| --- | --- |
| Connect to a Collector | [Environment variables][env], [SDK settings][sdk], [outage protection][outage] |
| Decide which spans to keep | [Tracing][tracing], [sampling][sampling], [performance guide][performance] |
| Change tracing without rebuilding the container | [Runtime switches](#runtime-switches) |
| Inspect a request | [Request details][request], [kernel events][kernel], [trace links][links] |
| Trace dependencies | [HTTP clients][clients], [Doctrine][db], [cache][cache], [Lock](#symfony-lock) |
| Enable Redis, API Platform, Security, Workflow, RateLimiter or Notifier | [Optional integrations](integrations.md) |
| Select baggage keys, AI calls or query diagnostics | [Propagation and diagnostics](diagnostics.md) |
| Trace background work | [Console][console], [Messenger][messenger], [Scheduler and Mailer][scheduler] |
| Trace templates or model calls | [Twig][twig], [Symfony AI][ai] |
| Export other signals | [Logs][logs], [metrics][metrics] |
| Investigate an individual request | [Diagnostics and profiling][diagnostics] |
| Review the data you send | [Data handling][privacy], [complete defaults][defaults] |

## Environment Variables

Choose a service name that identifies the application across deployments.
Use the same name in your HTTP and Messenger processes if they belong to the
same service.

```dotenv
# .env.local
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_SERVICE_NAME=bookshop
OTEL_TRACES_EXPORTER=otlp
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
OTEL_EXPORTER_OTLP_TIMEOUT=1000
```

The SDK checks the process environment during Composer autoloading. When
Symfony loads the flag later from a Dotenv file, the bundle starts the SDK
at kernel boot. Set the flag in the process environment if code needs
telemetry before the kernel boots.

| Variable | How to use it |
| --- | --- |
| `OTEL_PHP_AUTOLOAD_ENABLED` | Use `true` to initialize the SDK automatically. |
| `OTEL_SERVICE_NAME` | Name to search for in your backend. |
| `OTEL_RESOURCE_ATTRIBUTES` | Comma-separated resource attributes such as `service.version=1.5.0`. |
| `OTEL_TRACES_EXPORTER` | Select an installed trace exporter, such as `otlp`, `console` or `zipkin`. Use `none` to disable export. |
| `OTEL_METRICS_EXPORTER`, `OTEL_LOGS_EXPORTER` | Select an exporter for each signal. Enable the corresponding bundle integration as well. |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | Base URL. For HTTP, the exporter appends `/v1/traces`, `/v1/metrics` or `/v1/logs`. |
| `OTEL_EXPORTER_OTLP_METRICS_ENDPOINT` | Complete URL for metrics. A signal-specific endpoint takes precedence and includes its path. The same rule applies to the `TRACES` and `LOGS` variants. |
| `OTEL_EXPORTER_OTLP_PROTOCOL` | Choose `http/protobuf`, `http/json` or [gRPC][grpc] to match your receiver. |
| `OTEL_EXPORTER_OTLP_HEADERS` | Supply exporter headers through your secret store or use [Symfony Secrets][sdk]. |
| `OTEL_EXPORTER_OTLP_TIMEOUT` | Timeout in milliseconds. The SDK default is 10,000. Retries can increase total wait time. |
| `OTEL_TRACES_SAMPLER`, `OTEL_TRACES_SAMPLER_ARG` | Select a [sampling strategy][performance] and its argument. |
| `OTEL_METRIC_EXPORT_INTERVAL` | Default worker metric flush interval in milliseconds. |
| `OTEL_LOGRECORD_ATTRIBUTE_VALUE_LENGTH_LIMIT` | Limit the size of individual log attributes, such as stack traces. |
| `OTEL_PHP_DEBUG_SCOPES_DISABLED` | The bundle disables debug scopes outside debug mode when assertions are active, unless you've already set this variable. |

See the [PHP exporter guide][exporters] and the [OTLP endpoint rules][otlp]
for protocol-specific settings. If you use `OTEL_CONFIG_FILE`, review
[declarative SDK configuration][file] before mixing configuration sources.

### gRPC Transport

Install the PHP gRPC extension and the Composer transport. Enable the
extension in every PHP runtime that exports telemetry.

```console
$ pecl install grpc
$ composer require open-telemetry/transport-grpc
```

```dotenv
# .env.local
OTEL_EXPORTER_OTLP_PROTOCOL=grpc
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4317
```

Run [`traceway:doctor`][doctor] to check the required dependencies.
See [OTLP/gRPC](grpc.md) for the complete setup and a delivery test for
traces, metrics and logs.

## SDK Settings

You can start the SDK from the bundle and supply resource attributes and
exporter headers through Symfony configuration. The following example
assumes you've defined `APP_VERSION` and stored `OTEL_API_TOKEN` as a
[Symfony secret][secrets] or a protected environment variable.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    sdk:
        enabled: true
        autoload_enabled: true
        resource_attributes:
            service.version: '%env(APP_VERSION)%'
        exporter_otlp_headers:
            Authorization: 'Bearer %env(OTEL_API_TOKEN)%'
```

Configuring the `sdk` section enables it unless you explicitly set
`enabled: false`. The bundle merges these maps with `OTEL_RESOURCE_ATTRIBUTES`
and `OTEL_EXPORTER_OTLP_HEADERS`. The bundle's value wins for duplicate keys.

By default the bundle writes to `$_SERVER` and `$_ENV`. The SDK reads the
process environment first. If your container already sets one of these
variables, the bundle also updates the process environment on non-threaded
PHP builds. On threaded builds such as FrankenPHP it logs a warning and
leaves the variable alone, because `putenv()` changes state shared by all
threads. Add the values to the variable itself, or set `sdk.use_putenv` if
every application in the process uses the same values.

## When the Collector Is Down

A slow Collector can keep a PHP worker busy after the response has been sent.
Set a timeout appropriate for your network. If you'd prefer to drop telemetry
during an outage, enable the following protection for OTLP over HTTP.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    sdk:
        outage_protection:
            enabled: true
            max_retries: 0
            cooldown: 30
```

1. The first failed export starts a 30-second pause for that endpoint.
   `max_retries` caps the SDK's retry count before the pause.
2. Processes sharing the marker skip exports during the pause. Those batches
   are discarded. The bundle stores the marker in the kernel cache directory
   or falls back to the system temporary directory.
3. After the cooldown, one process tries the endpoint again. A successful
   attempt resumes delivery.

HTTP 400, 413 and 422 indicate a rejected payload and don't start a pause.
Authentication and path errors such as 401, 403 and 404 do. This feature
applies to `http/json` and `http/protobuf` only. Use the [health counter][health]
to track failed and skipped batches.

## Tracing

All options in this section are relative to `open_telemetry.traces`.
Set `enabled: false` to disable automatic tracing. Individual integrations
have their own `enabled` switch. The [complete defaults][defaults] show which
ones are active.

| Option | Default | Purpose |
| --- | --- | --- |
| `tracer_name` | `opentelemetry-symfony` | Instrumentation scope name. Set `OTEL_SERVICE_NAME` to name the application. |
| `propagator` | `w3c` | Trace context format. [AWS X-Ray][xray] adds `xray` and `w3c+xray`. |
| `id_generator` | `default` | Use `xray` for timestamp-prefixed trace IDs. |
| `max_spans_per_trace` | `0` | Cap spans in a local unit of work, including its main span. Zero disables the cap. |
| `flush.enabled` | `true` | Flush finished spans after responses and commands and when a Messenger worker becomes idle. |

### Request Details

Use path prefixes for exclusions. For example, `/health` also matches
`/health/live`. Set [metric exclusions][metrics] separately.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        excluded_paths: ['/health', '/_profiler', '/_wdt']
        captured_request_headers: ['X-Request-Id']
        captured_response_headers: ['X-Cache']
        redacted_query_parameters: ['invite_code']
```

| Option | Default | Effect |
| --- | --- | --- |
| `record_client_ip` | `true` | Disabling this also omits `network.peer.address` on request spans. |
| `record_user_id` | `false` | Record `user.id` if Symfony Security resolves the user. A lazy firewall can leave the field empty. |
| `captured_request_headers`, `captured_response_headers` | `[]` | Record listed headers as arrays under `http.request.header.*` and `http.response.header.*`. |
| `redacted_query_parameters` | `[]` | Add case-insensitive names to the built-in list of credentials and signatures. |
| `error_status_threshold` | `500` | Mark server responses at or above this code as errors. Allowed range is 500–599. |
| `record_exception_min_status` | `0` | Skip exception events for HTTP exceptions below this status. Set to 100–599 or use zero to keep all. |

The exception filter affects events independently of span status. For
example, setting it to `500` can remove a routine 404 exception while keeping
the request span and its response code.

To add an application attribute, use the active span. With [kernel tracing][kernel]
enabled, controller code runs inside a separate controller span.

```php
// src/Controller/BookController.php
use OpenTelemetry\API\Trace\Span;

// ... inside the controller action
Span::getCurrent()->setAttribute('catalog.search.field', 'title');
```

### Kernel Tracing

Kernel tracing is off by default. In 4.5, use `controller` mode to time
the controller and see the queries, templates and outgoing calls inside it.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        kernel:
            enabled: true
            mode: controller
```

If a listener returns the response before the controller runs, there is
no controller span. An [authorized diagnostic request][diagnostics] can
still capture kernel events when `diagnostics.capture_kernel_events` is on.

Set `mode: full` for the individual kernel events. This is the default
when you enable kernel tracing, including with `kernel: true`. A typical
controller that queries the database produces a trace like this.

```text
GET /books/{id}
├── kernel.request
├── kernel.controller
├── kernel.controller_arguments
├── BookController::show
│   └── SELECT books
└── kernel.response
```

The bundle also traces `kernel.view` and `kernel.exception` when dispatched.
Each event span carries `kernel.event`. The controller span carries
`code.function.name` and runs from the end of `kernel.controller_arguments`
until the next relevant kernel event.

The request span starts in a `kernel.request` listener. The bundle reconstructs
the event span when dispatch finishes, so a query run by a security listener
can appear directly under the request. The Symfony profiler still sees all
listeners.

If a listener turns an exception into a 403 or 404, the affected step keeps
its status unset. The request span owns the exception event. For occasional
investigations, you can [enable detail for one request][diagnostics].

### Links to the Trace

Set `traces.trace_url` to a URL template containing `{traceId}`. The Symfony
web profiler can then link directly to your tracing backend.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        trace_url: 'https://traces.example.com/trace/{traceId}'
```

| Twig function | Return value |
| --- | --- |
| `trace_id()` | Current trace ID, or `null` without a valid context |
| `trace_url()` | Backend URL for a sampled trace, or `null` when unavailable |
| `trace_meta()` | A `traceparent` meta tag for browser instrumentation, or an empty string |

Only show backend links to users who should have access to your tracing system.

### Your Own Processors and Sampler

List your application's span processors in execution order. Symfony service
IDs commonly match the fully qualified class names.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        span_processors: ['App\Telemetry\TenantSpanProcessor']
        sampler: 'App\Telemetry\CatalogSampler'
```

Implement `OpenTelemetry\SDK\Trace\SpanProcessorInterface` for processors
and `OpenTelemetry\SDK\Trace\SamplerInterface` for the sampler. Processors
run before export. A configured sampler replaces the sampler selected by
`OTEL_TRACES_SAMPLER`.

These settings use the SDK autoloader. Configure them before your application
first reads the global tracer provider. For simpler changes, use the
[span attributes, name resolvers or sampling voters][custom] available in 4.3.

## Outgoing HTTP beyond Symfony HttpClient

Configure outgoing requests under `traces.http_client`. Use `propagate_to`
to choose where to send trace context and baggage. Use `excluded_hosts`
to skip tracing a host entirely.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        http_client:
            propagate_to: ['inventory.example.com', '.internal.example.com']
            excluded_hosts: ['status.example.org']
            captured_request_headers: ['X-Request-Id']
            captured_response_headers: ['X-Cache']
```

An empty `propagate_to` list allows trace headers to every host. If you enable
[managed baggage](diagnostics.md#share-a-value-with-a-downstream-service),
only explicitly allowed hosts receive baggage. A leading dot matches the
domain itself and its subdomains. Host exclusions match exact hostnames.
The bundle skips URLs beginning with `OTEL_EXPORTER_OTLP_ENDPOINT` to avoid
tracing its own exports. Header capture sees explicitly supplied headers.
Headers supplied through a client's defaults may be unavailable.

| Client | Where the instrumentation runs |
| --- | --- |
| Symfony HttpClient | The default service and scoped clients |
| PSR-18 | Services exposing `Psr\Http\Client\ClientInterface`, optionally with `ResetInterface`. Set `psr18: false` to opt out. |
| Guzzle | Client services without a custom handler. Set `guzzle: false` to opt out. |

A PSR-18 decorator would hide additional interfaces or break a dependency
on the concrete client class. The bundle leaves those services intact.
Type-hint `ClientInterface` when you only need that contract. Run
[`traceway:doctor`][doctor] to see which clients were skipped.

If a decorated PSR-18 service wraps another instrumented client, the outer
decorator measures the call once. Use `excluded_services` to leave specific
service IDs undecorated for both traces and metrics.

### Using a Custom Guzzle Handler

When you supply your own Guzzle stack, inject the tracing middleware into
your client factory. Add the retry middleware before the tracing middleware
so each attempt gets its own span.

```php
// src/Http/InventoryClientFactory.php
namespace App\Http;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Traceway\OpenTelemetryBundle\HttpClient\Guzzle\OpenTelemetryMiddleware;

final class InventoryClientFactory
{
    public function __construct(
        private readonly OpenTelemetryMiddleware $tracing,
    ) {
    }

    public function create(callable $retry): Client
    {
        $stack = HandlerStack::create();
        $stack->push($retry, 'retry');
        $stack->push($this->tracing, OpenTelemetryMiddleware::NAME);
        $stack->unshift(
            OpenTelemetryMiddleware::parentContext(),
            OpenTelemetryMiddleware::PARENT_NAME,
        );

        return new Client(['handler' => $stack]);
    }
}
```

The outer middleware preserves the original parent even if the response is
read under another span. Adding retry middleware later, below tracing, puts
all attempts in a single span. See [HTTP limitations][limits] for redirects.

## Console

The bundle traces console commands by name. Argument and option values are
redacted. Leave `traces.console.record_arguments` disabled if commands accept
secrets or personal data.

The bundle excludes `messenger:consume` and `messenger:consume-messages`
because these commands can run for days. Messenger still traces individual
deliveries. Add command names to `traces.console.excluded_commands` to
extend the list. Set `trace_long_running_commands: true` to remove the two
built-in exclusions while keeping your own.

## Messenger

By default the bundle instruments the default bus and continues the
producer's trace when a worker receives a message. If you want to measure
each job separately, enable `root_spans`. Each consumer trace then links
back to the producer.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        messenger:
            all_buses: true
            root_spans: true
            excluded_messages: ['App\Message\RefreshHeartbeat']
```

Exclusions apply to dispatch and consumption. Specify a message class or
interface. [Broker metadata][brokers], `consumer_id` and optional RabbitMQ
routing keys are available in 4.3.

### One Message at a Time

Pass a `TraceStamp` when dispatching a message to override the strategy or
consumer span name for that delivery. Here the worker starts a linked trace
named `process catalog import`.

```php
use App\Message\ImportCatalog;
use Traceway\OpenTelemetryBundle\Messenger\TraceStamp;

// $bus is your MessageBusInterface service
$bus->dispatch(new ImportCatalog(), [
    new TraceStamp('catalog import', TraceStamp::LINK),
]);
```

Use `TraceStamp::CONTINUE` to keep the producer's trace. Omit either argument
or pass `null` to keep the corresponding default.

## Scheduler and Mailer

When Scheduler tracing is enabled, the task span describes the scheduled
work. Messenger skips the duplicate span for a directly scheduled message.
Disable this integration with `traces.scheduler.enabled: false`.

Mailer traces message creation and delivery separately. If you send mail
through Messenger, delivery appears in the worker. Leave
`traces.mailer.record_subject` disabled unless you've reviewed the subjects
for personal data.

## Symfony Lock

Install `symfony/lock`, configure [a Symfony lock store](https://symfony.com/doc/current/lock.html)
and set `traces.lock.enabled: true`. The bundle instruments the default and
named Symfony factories. Under an active trace, a call to `acquire()` or
`acquireRead()` produces a `lock.acquire` span. The duration includes time
waiting for the lock. It ends when the call returns or throws.

Use `traceway.lock.mode`, `traceway.lock.blocking` and
`traceway.lock.acquired` to distinguish contention from a store error.
A busy lock can return `false` without an error. An exception sets the
error status and records its class. The span omits the resource name
and exception message. Release and refresh calls produce no spans.

## Redis, API Platform, Workflow and Security

Set `traces.redis`, `traces.api_platform`, `traces.workflow` or
`traces.security` to `true` to enable an integration. See [optional
integrations](integrations.md) for dependencies, client selection
and the data each one records.

## Doctrine DBAL

Enable [query diagnostics](diagnostics.md#identify-repeated-and-slow-queries)
to investigate repeated queries and slow statements without exporting SQL.
The limits apply separately to each recorded unit of work.

Start with the query count and total duration on the main span. If you need
to see the slowest statements, set a duration threshold and limit the number
of spans per trace.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        doctrine:
            min_duration_ms: 5
            max_spans_per_trace: 50
            record_statements: sanitized
```

| Option under `traces.doctrine` | Default | Effect |
| --- | --- | --- |
| `connections` | `[]` | Limit tracing to these DoctrineBundle connection names. An empty list includes every connection. |
| `only_with_parent` | `true` | Skip statements outside an active parent. A long-running command's own span doesn't qualify, which keeps idle polling out of traces. |
| `min_duration_ms` | `0` | Keep slower statements and failures. Faster statements still contribute to the main span's totals. |
| `max_spans_per_trace` | `0` | Zero allows unlimited DB spans. The active parent records `traceway.db.spans_dropped` when the limit is reached. |
| `record_statements` | `false` | `sanitized` masks string and numeric literals and removes comments. `true` records the original SQL, which can contain secrets. |
| `max_statement_length` | `16384` | Maximum bytes of recorded SQL after masking. Zero removes the limit. |
| `propagate_context` | `false` | Add a trace comment to SQL sent to the database. |

All traced connections in a request or message share one database limit.
Failed connection attempts and failed calls to `prepare()` also count.
Fibers that inherit the same request context share its limit. A separate
request keeps its own count even when the two Fibers take turns running.

With kernel tracing enabled, a controller span can carry the dropped count.
Look across the trace for the last reported total. The separate
`traces.max_spans_per_trace` limit applies across integrations.

### Selecting Connections

Set `traces.doctrine.connections` and `metrics.doctrine.connections`
independently. For example, trace only the primary database and measure
both the primary and the reporting database.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        doctrine:
            connections: [primary]
    metrics:
        enabled: true
        doctrine:
            enabled: true
            connections: [primary, reporting]
```

Use the names under `doctrine.dbal.connections`. The bundle passes them
to DoctrineBundle's middleware registration. Manually created connections
use the middleware you pass to DBAL.

### Naming the Trace in the Database

Enable `traces.doctrine.propagate_context` to find the trace associated with
an entry in the database's slow query log. For a sampled span, the bundle
appends a [SQL comment][sql] with the propagated context, excluding baggage.

```sql
SELECT * FROM books WHERE id = ?
/*traceparent='00-7e83bd377e83bd377e83bd377e83bd37-4016f9004016f900-01'*/
```

The comment changes the statement text. Check how this affects query
grouping and plan caching on your database before enabling it in production.

## Cache

The bundle traces `get()`, `delete()`, `clear()` and `invalidateTags()` on
supported Symfony cache pools. Set `traces.cache.excluded_pools` to a list
of pool service IDs. By default `only_with_parent` suppresses background
reads outside an active operation. The bundle skips pools configured with
`early_expiration_message_bus` because Symfony needs the original pool to
refresh items asynchronously.

In 4.3, `redact_keys` masks cache keys and tags by default. Enable `psr6`
to trace single-item and bulk reads, existence checks, deletions, immediate
and deferred saves and commits. Bulk spans record the key count. A lazy
`getItems()` span ends when the pool returns the iterable, before iteration.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        cache:
            psr6: true
            min_duration_ms: 5
            misses_are_spans: true
            excluded_pools: ['cache.system']
```

This keeps failures, slow operations and fast misses on `get()`, `getItem()`
and `hasItem()`. With a positive threshold, the bundle creates the span
after the operation finishes. A query in a cache callback then appears
alongside the cache span. At the default threshold of zero, the query is a
child of the cache span.

## Twig

Each render, including a nested include, creates a span. To skip templates
by name prefix, set `traces.twig.excluded_templates` to a list such as
`['@WebProfiler/', '@Debug/']`. See also [links to the trace][links].

## Symfony AI

With `symfony/ai-bundle` 1.0 installed, a support request might produce this
sequence of spans.

```text
invoke_agent support
├── chat gpt-5
├── execute_tool order_status
└── chat gpt-5
```

Model spans include the provider, model, request options, token usage and
finish reason when available. Streaming spans stay open through the final
chunk and can report time to the first chunk. Cache and failover wrappers
defer to the platforms that make the calls.

`traces.ai.record_content` defaults to `false`. If enabled, the bundle can
record unredacted prompts, answers, tool arguments and results. The default
`max_content_length` is 4,096 bytes per text. Review the settings for
[diagnostic capture][diagnostics] separately. You can collect
[AI metrics][ai-metrics] without recording content.
To restrict capture to particular routes, commands or message classes,
configure [inclusion and exclusion lists](diagnostics.md#capture-ai-content-for-selected-operations).

Use `excluded_routes`, `excluded_commands`, `excluded_messages` and
`excluded_content` under `traces.ai` to limit which conversations and
content groups can leave your application. The [privacy guide](privacy.md)
explains how these settings interact with diagnostics.

## Logs

Monolog correlation adds `trace_id`, `span_id` and `trace_flags` to records
when trace context is available. Disable it with
`logs.correlation.enabled: false`. Export is a separate integration and
requires `symfony/monolog-bundle` and a configured SDK logger provider.

Set `OTEL_LOGS_EXPORTER=otlp` and choose which records to send.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    logs:
        export:
            enabled: true
            level: warning
            excluded_channels: ['deprecation']
            excluded_http_codes: [404, 405]
```

- `level` is the minimum Monolog level. It defaults to `debug`.
- `excluded_channels` skips entire channels. `excluded_http_codes` checks
  the HTTP exception in the record's context. A status code mentioned only
  in the message won't match.
- `capture_code_attributes` enables a backtrace when Monolog introspection
  data is unavailable. It's disabled by default.
- `unprefixed_attributes` flattens context and extra fields by default.
  Set it to `false` to keep the Monolog prefixes.

A repeated message still produces a record on each occurrence. To reduce
volume, adjust the level or channels, limit attribute length or filter
records in your Collector. Trace sampling doesn't suppress log export.

## Metrics

Set `metrics.enabled: true` to register `MeterRegistryInterface`. Enable
each built-in integration separately. The [metrics guide][metrics] covers
instrument names, exclusions, custom instruments, temporality and flushing.

## Diagnostics and Profiling

Both features are opt-in. Use [authorized request diagnostics][diagnostics]
for a single recording request. Use [request profiling][profiles] to sample
stacks with Excimer and upload them to Pyroscope. Review the separate
credentials, sampling rates and data limits before enabling either feature.

## What Leaves Your Application

Add field names to `privacy.redacted_fields` to mask them in structured
data. See [Protecting Sensitive Data](privacy.md) for the scope of the
rules and the limits of free-text redaction.

- **Trace context.** By default outbound calls can carry trace context and
  baggage to any host. Use `traces.http_client.propagate_to` to restrict
  destinations. Redirects handled inside a transport can preserve headers.
  Review your redirect policy as well.
- **Incoming headers.** A remote `traceparent` can influence a parent-based
  sampler. Set your trust policy at the application boundary. The SDK may
  log malformed `tracestate` values.
- **Credentials.** The bundle masks common token and signature parameters
  in captured URLs, including URLs in log and exception messages. [Version
  4.3][upgrade] expands the list. Free text and arbitrary log fields can
  still contain sensitive values.
- **Header values.** Even when listed for capture, `Authorization`,
  `Proxy-Authorization`, `Cookie`, `Set-Cookie`, `X-Api-Key`, `X-Auth-Token`,
  `X-Traceway-Diagnostics` and `X-Profile-Token` are recorded as `REDACTED`.
- **Application data.** Review user identifiers, client IP addresses,
  database errors, email subjects, console arguments and AI content. A
  database error can include a duplicate key even when SQL text is disabled.

## Keeping Telemetry Volume Down

Start with [sampling and span limits][performance]. Keep automatic worker
flushing enabled unless you have another export strategy. Repeat path and
host exclusions under `metrics` if you want to suppress both signals.

## Complete Defaults

These are the defaults for 4.5. Use the smaller examples above
to override individual settings. In particular, a copied `enabled: false`
keeps an optional section disabled even when you add other options.

<details>
<summary>Show all configuration keys and defaults</summary>

```yaml
open_telemetry:
    enabled: true
    privacy:
        redacted_fields: []
    diagnostics:
        enabled: false
        token: ''
        max_per_minute: 5
        max_statements: 0
        capture_kernel_events: false
        capture_cache: false
        capture_ai_content: false
    profiling:
        enabled: false
        active: true
        transport: null
        async: false
        max_in_flight: 4
        upload_deadline_ms: 5
        endpoint: ''
        application: symfony
        request_rate: 0.0
        clock: wall
        frequency: 50
        max_depth: 128
        max_samples: 1000
        timeout_ms: 100
    legacy_messaging_system: false
    traces:
        enabled: true
        propagator: w3c
        id_generator: default
        tracer_name: opentelemetry-symfony
        excluded_paths: []
        record_client_ip: true
        record_user_id: false
        captured_request_headers: []
        captured_response_headers: []
        redacted_query_parameters: []
        trace_url: null
        span_processors: []
        max_spans_per_trace: 0
        sampling_voters: []
        baggage:
            enabled: false
            allowed_keys: []
            max_entries: 16
            max_value_bytes: 256
            max_bytes: 2048
        sampler: null
        flush:
            enabled: true
        error_status_threshold: 500
        record_exception_min_status: 0
        console:
            enabled: true
            excluded_commands: []
            record_arguments: false
            trace_long_running_commands: false
        http_client:
            enabled: true
            excluded_hosts: []
            excluded_services: []
            captured_request_headers: []
            captured_response_headers: []
            propagate_to: []
            psr18: true
            guzzle: true
        messenger:
            enabled: true
            consumer_id: null
            record_routing_key: false
            root_spans: false
            all_buses: false
            excluded_messages: []
        api_platform:
            enabled: false
        workflow:
            enabled: false
        security:
            enabled: false
        redis:
            enabled: false
            clients: []
        notifier:
            enabled: false
        rate_limiter:
            enabled: false
        lock:
            enabled: false
        doctrine:
            enabled: true
            active: true
            connections: []
            record_statements: false
            only_with_parent: true
            min_duration_ms: 0
            propagate_context: false
            max_statement_length: 16384
            max_spans_per_trace: 0
            diagnostics:
                enabled: false
                repeat_threshold: 5
                slow_query_ms: 100
                max_patterns: 64
                max_events: 16
        cache:
            enabled: true
            active: true
            psr6: false
            redact_keys: true
            misses_are_spans: false
            excluded_pools: []
            only_with_parent: true
            min_duration_ms: 0
        twig:
            enabled: true
            active: true
            excluded_templates: []
        scheduler:
            enabled: true
        ai:
            enabled: true
            record_content: false
            included_routes: []
            included_commands: []
            included_messages: []
            excluded_routes: []
            excluded_commands: []
            excluded_messages: []
            excluded_content: []
            max_content_length: 4096
        kernel:
            enabled: false
            mode: full
        mailer:
            enabled: true
            record_subject: false
    metrics:
        enabled: false
        health: false
        meter_name: opentelemetry-symfony
        temporality: null
        flush:
            enabled: true
            interval: null
        messenger:
            enabled: false
            all_buses: false
            excluded_queues: []
            worker: false
        doctrine:
            enabled: false
            connections: []
        http_server:
            enabled: false
            excluded_paths: []
        http_client:
            enabled: false
            excluded_hosts: []
        ai:
            enabled: false
        mailer:
            enabled: false
    logs:
        correlation:
            enabled: true
        export:
            enabled: false
            level: debug
            capture_code_attributes: false
            unprefixed_attributes: true
            excluded_channels: []
            excluded_http_codes: []
    sdk:
        enabled: false
        autoload_enabled: false
        use_putenv: false
        resource_attributes: []
        outage_protection:
            enabled: false
            max_retries: 0
            cooldown: 30
        exporter_otlp_headers: []
```

</details>

[install]: ../README.md#installation
[env]: #environment-variables
[sdk]: #sdk-settings
[outage]: #when-the-collector-is-down
[tracing]: #tracing
[sampling]: #your-own-processors-and-sampler
[performance]: performance.md
[request]: #request-details
[kernel]: #kernel-tracing
[links]: #links-to-the-trace
[clients]: #outgoing-http-beyond-symfony-httpclient
[db]: #doctrine-dbal
[cache]: #cache
[console]: #console
[messenger]: #messenger
[scheduler]: #scheduler-and-mailer
[twig]: #twig
[ai]: #symfony-ai
[logs]: #logs
[metrics]: metrics.md
[diagnostics]: 4.3.md#authorized-request-diagnostics
[privacy]: #what-leaves-your-application
[defaults]: #complete-defaults
[grpc]: #grpc-transport
[exporters]: https://opentelemetry.io/docs/languages/php/exporters/
[otlp]: https://opentelemetry.io/docs/specs/otel/protocol/exporter/
[file]: doctor.md#with-a-configuration-file
[doctor]: doctor.md
[secrets]: https://symfony.com/doc/current/configuration/secrets.html
[health]: 4.3.md#health-metrics
[xray]: aws-xray.md
[custom]: 4.3.md#customize-spans
[limits]: semantic-conventions.md#known-limitations
[brokers]: 4.3.md#messenger
[sql]: https://google.github.io/sqlcommenter/spec/
[ai-metrics]: metrics.md#symfony-ai
[profiles]: profiling.md
[upgrade]: 4.3.md#before-upgrading
