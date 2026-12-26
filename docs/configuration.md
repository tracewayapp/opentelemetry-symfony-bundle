# Configuration

Read the [4.3 guide](4.3.md) for the upgrade switches, profiling requirements, diagnostics safeguards and custom span services.

All options are optional — the bundle works out of the box with zero configuration. Create `config/packages/open_telemetry.yaml` to customize:

```yaml
open_telemetry:
    legacy_messaging_system: false            # also emit the deprecated messaging.system key during migration

    diagnostics:                              # see the 4.3 guide for authorization and limits
        enabled: false
        token: ''                             # use '%env(TRACEWAY_DIAGNOSTICS_TOKEN)%' when enabled
        max_per_minute: 5                     # per shared cache directory
        max_statements: 0                     # up to 100 sanitized SQL events
        capture_kernel_events: false
        capture_cache: false
        capture_ai_content: false             # sensitive, unredacted

    profiling:
        enabled: false
        endpoint: ''                          # Pyroscope base URL, e.g. https://profiles.example.org
        application: symfony
        request_rate: 0.0                     # fraction of recording requests outside authorized diagnostics
        clock: wall                           # wall or cpu
        frequency: 50                         # Hz
        max_depth: 128
        max_samples: 1000
        timeout_ms: 100

    traces:
        max_spans_per_trace: 0                # local request, command or message, including the main span
        sampling_voters: []                   # ordered service IDs for root spans
        enabled: true
        tracer_name: 'opentelemetry-symfony'

        excluded_paths: []                    # e.g. [/health, /_profiler, /_wdt]
        record_client_ip: true                # disable for GDPR
        record_user_id: false                 # true = user.id on the request span (requires symfony/security-bundle; often an e-mail address)
        captured_request_headers: []          # e.g. [X-Tenant]: recorded as http.request.header.x-tenant; credentials only as "REDACTED"
        captured_response_headers: []         # e.g. [X-Cache]: recorded as http.response.header.x-cache
        redacted_query_parameters: []         # additional names, e.g. [invite_code], on top of built-in credentials
        trace_url: ~                          # e.g. 'https://traces.example.com/trace/{traceId}': see "Links to the trace" below
        span_processors: []                   # ids of your own SpanProcessorInterface services, see "Your own processors and sampler" below
        sampler: ~                            # id of your own SamplerInterface service, instead of OTEL_TRACES_SAMPLER
        error_status_threshold: 500           # 500-599; 4xx is never an error on a server span
        record_exception_min_status: 0        # e.g. 500 = skip recordException() for HTTP exceptions below 500 (404 bot probes); 0 = record all

        console:
            enabled: true
            excluded_commands: []             # e.g. [cache:clear, assets:install]; always merged with the long-running defaults below
            record_arguments: false           # true = values of arguments and options in process.command_args, passwords included
            trace_long_running_commands: false                 # true = also trace messenger:consume(-messages)

        http_client:
            enabled: true
            excluded_hosts: []                # OTLP endpoint is auto-excluded; applies to Symfony HttpClient, PSR-18 and Guzzle
            excluded_services: []             # service ids left undecorated across Symfony HttpClient, PSR-18 and Guzzle
            captured_request_headers: []      # as above, on CLIENT spans; headers set through default options are not seen
            captured_response_headers: []
            propagate_to: []                  # e.g. [partner.com, .example.com]: only these hosts receive traceparent and baggage; empty = every host
            psr18: true                       # decorate PSR-18 clients that implement only ClientInterface
            guzzle: true                      # traced handler stack for GuzzleHttp\Client services without their own handler

        messenger:
            enabled: true
            consumer_id: ~                    # optional messaging.client.id on consume spans
            record_routing_key: false         # RabbitMQ only, may contain customer data
            root_spans: false                 # true = standalone traces per consumed message
            all_buses: false                  # true = middleware on every bus, not only the default one
            excluded_messages: []             # message classes (FQCN) skipped on dispatch and consume; with doctrine.only_with_parent their handler's queries stay untraced too

        scheduler:
            enabled: true                     # suppresses parallel Messenger spans for scheduled tasks

        mailer:
            enabled: true
            record_subject: false             # subjects can be PII

        doctrine:
            enabled: true
            record_statements: false          # sanitized = SQL as db.query.text with literals masked; true = SQL as it was sent
            only_with_parent: true            # false = emit DB spans even without an active parent span (pre-3.4.1 behavior, incl. messenger transport poll noise)
                                              # a long-running command's own span does not count as a parent, so worker poll queries stay suppressed
            min_duration_ms: 0                # e.g. 5 = only statements this slow, and failed ones, get a span; all are counted on the request span
            propagate_context: false          # true = trace context as a comment in every statement, see "Naming the trace in the database" below
            max_statement_length: 16384       # bytes of db.query.text kept per statement, with record_statements; longer ones are cut; 0 = no limit
            max_spans_per_trace: 0            # e.g. 200 = after 200 DB spans in one trace further statements run untraced and the parent span gets traceway.db.spans_dropped

        cache:
            enabled: true
            psr6: false                       # add single-item and bulk reads, writes, deletes and commit
            redact_keys: true                 # masks cache.key and cache.tags
            misses_are_spans: false           # include fast single-item misses below min_duration_ms
            excluded_pools: []                # e.g. [cache.system, cache.validator, cache.serializer]
            only_with_parent: true            # false = also outside a request, command or message, incl. a worker polling its schedule
            min_duration_ms: 0                # e.g. 5 = only operations this slow, and failed ones, get a span; hits and misses are counted on the request span
                                              # with it a span is created once the operation is over, so what a miss ran is beside it, not below it

        propagator: w3c                       # w3c (default) | xray | w3c+xray — see [AWS X-Ray](aws-xray.md)
        id_generator: default                 # default | xray — see [AWS X-Ray](aws-xray.md)

        twig:
            enabled: true
            excluded_templates: []            # e.g. ['@WebProfiler/', '@Debug/']

        ai:                                   # Symfony AI, requires symfony/ai-bundle 1.0
            enabled: true
            record_content: false             # true = prompts, answers, tool arguments and results; nothing in them is redacted
            max_content_length: 4096          # bytes per recorded text

        flush:
            enabled: true                     # export after each request, command and idle worker loop

        kernel:
            enabled: false                    # true = a span per kernel event and one for the controller, see "Kernel tracing" below

    metrics:
        enabled: false
        health: false                         # traceway.instrumentation.events by traceway.reason
        meter_name: 'opentelemetry-symfony'
        temporality: ~                        # auto | delta | cumulative | lowmemory; auto = delta under PHP-FPM, mod_php and other per-request runtimes. An explicit OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE wins

        flush:
            enabled: true                     # required in worker runtimes; see docs/metrics.md
            interval: ~                       # unset follows OTEL_METRIC_EXPORT_INTERVAL (SDK default: 60 s)

        messenger:
            enabled: false
            all_buses: false                  # true = middleware on every bus, not only the default one
            excluded_queues: []

        doctrine:
            enabled: false

        http_server:
            enabled: false
            excluded_paths: []                # same prefix-match rules as tracing excluded_paths; set separately from traces

        http_client:
            enabled: false
            excluded_hosts: []                # OTLP endpoint is auto-excluded; set separately from traces

        mailer:
            enabled: false

        ai:
            enabled: false                    # gen_ai.* token counts and durations, requires symfony/ai-bundle 1.0

    logs:
        correlation:
            enabled: true                     # inject trace_id/span_id into log records

        export:
            enabled: false                    # OTel Logs API export (requires symfony/monolog-bundle)
            level: debug
            capture_code_attributes: false    # fallback debug_backtrace when IntrospectionProcessor is absent
            unprefixed_attributes: true       # flat context/extra attributes (matches Java/Python/.NET/JS)
            excluded_http_codes: []           # e.g. [404, 405] drops records whose exception is an HttpExceptionInterface with that code (bot-probe noise)
            excluded_channels: []             # e.g. [deprecation, php] drops whole Monolog channels before export
    sdk:
        enabled: false                        # Implicitly true when any other sdk.* key is set.
        autoload_enabled: false               # Start the SDK from bundle config, for when OTEL_PHP_AUTOLOAD_ENABLED is not in the environment.
        use_putenv: false                     # Also write via putenv() (not thread-safe).
        resource_attributes: []               # Merged into OTEL_RESOURCE_ATTRIBUTES; bundle wins. Example: {'service.version': '%env(APP_VERSION)%'}
        outage_protection:                    # see "When the collector is down" below
            enabled: false
            max_retries: 0                    # retries before exports pause
            cooldown: 30                      # seconds without exports after one failed
        exporter_otlp_headers: []             # Merged into OTEL_EXPORTER_OTLP_HEADERS; bundle wins. Example: {'Authorization': 'Bearer %env(OTEL_API_BEARER_TOKEN)%'}
```

Upgrading from v1.x? See [UPGRADE-2.0.md](../UPGRADE-2.0.md) for the flat→nested mapping and migration notes.

## Kernel tracing

The request span tells how long a request took, not where the time went before and after the controller. `traces.kernel.enabled: true` splits it into the steps of the HTTP kernel:

```
GET /articles/{id}
├─ kernel.request
├─ kernel.controller
├─ kernel.controller_arguments
├─ ArticleController::show
│  └─ SELECT article
└─ kernel.response
```

- `kernel.request`, `kernel.controller`, `kernel.controller_arguments`, `kernel.view`, `kernel.response` and `kernel.exception` each get an INTERNAL span with a `kernel.event` attribute.
- The controller gets an INTERNAL span named after it, with `code.function.name`. It runs from the end of `kernel.controller_arguments` to the next kernel event, and is active meanwhile, so the controller's queries and HTTP calls are its children.
- `kernel.request` is the one step whose span is not active while it runs: the request span itself is started by a `kernel.request` listener, so this span is created when the event ends, from the time it started. Spans opened by its listeners, such as a query from a security user provider, are children of the request span. They still fall within `kernel.request` on the timeline.
- A step an exception escaped from is failed only when the request is. The router's 404, the firewall's 403 and an exception a listener turns into a 409 leave it unset, like the request span. The exception itself is recorded once, on the request span.
- `traceway.db.spans_dropped` (see `traces.doctrine.max_spans_per_trace`) goes on the span that is active when a statement is skipped. With kernel tracing, statements run by the controller put it on the controller span, no longer on the request span; filter on any span of the trace rather than on the server span. The count covers the whole trace, so when statements are skipped in several steps, the last of them carries the total.

It is off by default because it adds five or six spans to every traced request. To find the slowest step of a route:

```
{ span.http.route = "/articles/{id}" } >> { span.kernel.event != nil } | quantile_over_time(duration, .95) by (name)
```

In dev, the profiler keeps seeing every listener: the bundle decorates `event_dispatcher` inside the profiler's own decorator.

## Environment Variables

| Variable | Example | Description |
|---|---|---|
| `OTEL_PHP_AUTOLOAD_ENABLED` | `true` | Enable SDK auto-initialization. Works from the environment and from `.env`: the SDK looks for it before Symfony reads `.env`, so the bundle starts the SDK at boot in that case |
| `OTEL_SERVICE_NAME` | `my-symfony-app` | Service name shown in your backend |
| `OTEL_TRACES_EXPORTER` | `otlp` | Traces exporter (`otlp`, `zipkin`, `console`, `none`) |
| `OTEL_LOGS_EXPORTER` | `otlp` | Logs exporter (`otlp`, `console`, `none`) — only used when `logs.export.enabled: true` |
| `OTEL_METRICS_EXPORTER` | `otlp` | Metrics exporter (`otlp`, `console`, `none`) — only used when `metrics.enabled: true` |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | `http://localhost:4318` | Collector/backend endpoint |
| `OTEL_EXPORTER_OTLP_PROTOCOL` | `http/json` | Protocol (`http/json`, `http/protobuf`, `grpc`). `grpc` is **not** included out of the box — see [gRPC transport](#grpc-transport) below. |
| `OTEL_EXPORTER_OTLP_TIMEOUT` | `1000` | Milliseconds one export attempt may take (SDK default: 10000) — see [When the collector is down](#when-the-collector-is-down) |
| `OTEL_EXPORTER_OTLP_METRICS_ENDPOINT` | `http://localhost:4318/v1/metrics` | Override the generic endpoint for metrics |
| `OTEL_LOGRECORD_ATTRIBUTE_VALUE_LENGTH_LIMIT` | `2048` | Truncate long log attribute values (stack traces, dumped context). Records in the field average ~4 KB; most of it is context. |
| `OTEL_PHP_DEBUG_SCOPES_DISABLED` | `1` | Skip OTel's `DebugScope` (a `debug_backtrace()` per span activation) when `zend.assertions=1`. The bundle sets it automatically when `kernel.debug` is false. |

See the [OpenTelemetry SDK docs](https://opentelemetry.io/docs/languages/php/exporters/) for all available options.

### gRPC transport

The bundle ships only the pure-PHP OTLP transports (`http/json`, `http/protobuf`). To use `OTEL_EXPORTER_OTLP_PROTOCOL=grpc` you must additionally install:

- `ext-grpc` (PECL extension)
- `open-telemetry/transport-grpc` (composer package)
- `ext-protobuf` is also recommended (already covered by the protobuf protocol guidance above).

```bash
pecl install grpc
composer require open-telemetry/transport-grpc
```

Run `bin/console traceway:doctor` after installing — it will warn if `grpc` is selected without the required pieces.

## When the collector is down

PHP exports from the process that served the request. A collector that refuses connections costs milliseconds, but one that does not answer, because of a firewall or a hung host, costs `OTEL_EXPORTER_OTLP_TIMEOUT` (10 s) for every signal of every request, during which a PHP-FPM worker serves nobody. SDK releases that retry regardless of the time used (1.15 does, 1.21 does not) wait four times as long: 40 seconds.

```yaml
open_telemetry:
    sdk:
        outage_protection:
            enabled: true
```

The first export that fails then pauses all exports to that collector for `cooldown` seconds, for every PHP process of the application, and telemetry produced meanwhile is dropped. Set `OTEL_EXPORTER_OTLP_TIMEOUT=1000` as well, so the attempt that finds out is short. A collector that refuses one payload (400, 413 or 422) pauses nothing: it is up. Any other failure pauses, a 401, 403 or 404 included: until the token or the endpoint is fixed, every export would fail the same way and log it. Applies to `http/json` and `http/protobuf`, not to `grpc`. After the cooldown, one process finds out whether the collector is back while the others go on dropping. The state is a file in the kernel's cache directory, or in the system's temporary directory when that one is read-only.

## Request details

Three options put more on the request span. All are off by default, since what they record can be personal data.

- `traces.record_user_id: true` sets `user.id` to the authenticated user's identifier, at the moment the firewall stores its token. A lazy firewall is not forced to authenticate, so a request that never needed the user has no `user.id`.
- `traces.captured_request_headers` and `traces.captured_response_headers` list headers to record. `traces.http_client` has the same two options for outgoing requests. `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie`, `X-Api-Key` and `X-Auth-Token` are recorded as `REDACTED` when listed.

For anything else, set attributes yourself. In a controller, the active span is the request span, unless `traces.kernel` is on:

```php
use OpenTelemetry\API\Trace\Span;

Span::getCurrent()->setAttribute('shop.order.id', $order->getId());
```

## Symfony AI

With `symfony/ai-bundle` 1.0 installed, agents, model calls and tools are traced without configuration, in the [GenAI conventions](https://github.com/open-telemetry/semantic-conventions-genai):

```
invoke_agent support
├─ chat gpt-5
├─ execute_tool order_status
└─ chat gpt-5
```

A model call records provider, model, request options, token usage (cached and reasoning tokens apart) and finish reason. That includes streamed answers, whose span ends with the last chunk and carries the time to the first one. Platforms of the `cache` and `failover` kind are left out, since the platforms behind them are traced. Prompts and answers require `traces.ai.record_content: true` or [authorized diagnostics](4.3.md#authorized-request-diagnostics) with `capture_ai_content: true`. `metrics.ai.enabled: true` adds the [token and duration metrics](metrics.md#symfony-ai).

## Links to the trace

With `traces.trace_url` set to where your backend shows a trace, the web profiler links to it: the toolbar shows the trace ID, and the panel a button. Three Twig functions do the same for your templates:

| Function | Result |
|---|---|
| `trace_id()` | The current trace ID, for an error page your support asks about |
| `trace_url()` | The link, or nothing when the sampler left the request out |
| `trace_meta()` | `<meta name="traceparent" …>`, from which browser instrumentation continues the trace |

## Your own processors and sampler

```yaml
open_telemetry:
    traces:
        span_processors: [App\Telemetry\TenantSpanProcessor]
        sampler: App\Telemetry\PriorityCustomerSampler
```

Both are services, so they can use the rest of your application. Processors run in this order, before spans are exported. They are built when the first span needs the SDK, and apply when `OTEL_PHP_AUTOLOAD_ENABLED` starts it; everything else about it still comes from the environment.

## One message at a time

`TraceStamp` overrides for a single message how its span is named and whether it continues the trace it was dispatched in:

```php
use Traceway\OpenTelemetryBundle\Messenger\TraceStamp;

$bus->dispatch($message, [new TraceStamp('nightly import', TraceStamp::LINK)]);
```

`LINK` starts a trace of its own that links back, as `root_spans: true` does for every message; `CONTINUE` is the opposite. Leave out either argument to keep the configured behavior.

## Naming the trace in the database

`traces.doctrine.propagate_context: true` appends the trace context to each statement, in the format of [SQL commenter](https://google.github.io/sqlcommenter/spec/):

```sql
SELECT * FROM orders WHERE id = ? /*traceparent='00-7e83bd37…-4016f900…-01'*/
```

The slow query log and tools like `pg_stat_activity` then name the trace a statement belongs to. Only sampled requests get the comment, and it holds no baggage. It makes the text of every statement unique, which costs MySQL, Oracle and SQL Server their cached plans, so measure before you leave it on.

## What leaves your application

Telemetry is copied to another system, so the bundle records little that is personal by default. What is worth knowing:

- **Outgoing requests carry the trace context to every host**, and with it any `baggage` your own clients sent. `traces.http_client.propagate_to` limits both to the hosts you name. Redirects that Symfony HttpClient follows by itself keep the headers.
- **Clients can choose their trace.** A `traceparent` header is honoured as W3C asks, including one that says "not sampled". Drop the header at your edge, or use a sampler that is not parent-based, where that matters.
- **Exception messages are recorded.** URLs in them, in log messages and in log context are redacted like `url.full`, and so are the arguments of a failed `RunCommandMessage` or `RunProcessMessage`. Values a database puts into its own errors are not: PostgreSQL names the duplicate key, for example.
- **`record_client_ip: false`** also leaves out `network.peer.address`, which is the client's address when no proxy is in front.
- **A malformed `tracestate` header ends up in PHP's error log.** The SDK continues the trace and writes a warning that quotes the header, for every such request. `OTEL_LOG_LEVEL=error` silences it, and so does dropping the header at your edge.

## Keeping telemetry volume down

A few defaults exist because they are the difference between a few MB and a few GB per day. `bin/console traceway:doctor` flags the runtime ones.

**Worker commands.** `messenger:consume` and `messenger:consume-messages` are excluded from console tracing: their span would stay open for the life of the process, and every idle transport poll (`BEGIN` / `SELECT messenger_messages` / `COMMIT`) would be recorded under it. Per-message tracing comes from the Messenger middleware instead. Anything you put in `traces.console.excluded_commands` is *added* to that list, so you cannot lose it by accident; `trace_long_running_commands: true` opts back in deliberately.

`traces.doctrine.only_with_parent` (on by default) is the second line of defence: DB queries with no active parent span are dropped, and a long-running command's own span does not count as a parent — so poll queries stay out even when you trace the worker.

**Assertions.** With `zend.assertions=1`, OpenTelemetry's `Context::activate()` wraps every scope in a `DebugScope`, which captures a `debug_backtrace()`. `php.ini-production` ships `zend.assertions=0`; staging boxes copied from a dev config often do not. The bundle sets `OTEL_PHP_DEBUG_SCOPES_DISABLED` at boot when `kernel.debug` is false, and the doctor warns when assertions are on.

**Log volume.** The bundle filters log records by level (`logs.export.level`), by channel (`excluded_channels`), and by HTTP status of a context exception (`excluded_http_codes`). All three are static predicates — none of them can cap *repetition*, so one record logged in a loop still exports once per iteration. If that becomes a problem, the levers are `level`, `OTEL_LOGRECORD_ATTRIBUTE_VALUE_LENGTH_LIMIT` to cut the bytes per record, and a Collector in front of your backend (`filterprocessor`, or a log-dedup processor) for anything policy-shaped. OpenTelemetry defines no dedup or sampling for logs at the SDK level — sampling is a trace concept.

**Log channels.** `logs.export.excluded_channels` drops whole Monolog channels before export — `deprecation` and `php` are the usual candidates, since framework diagnostics otherwise land in your log storage. monolog-bundle's own `channels` key on the `opentelemetry` handler covers inclusive/exclusive rules if you need them.

**Metrics exclusions.** `metrics.http_server.excluded_paths` and `metrics.http_client.excluded_hosts` are independent of their tracing counterparts, so excluding `/health` from traces still measures it — usually what you want for an uptime signal. Repeat the list under `metrics` when you want a path or host dropped from both signals.

## Outgoing HTTP beyond Symfony HttpClient

`traces.http_client` covers three client families with one set of attributes, exclusions and the same W3C propagation:

- **Symfony HttpClient**: the `http_client` service and every scoped client are decorated.
- **PSR-18**: a service whose class implements only `Psr\Http\Client\ClientInterface` (and optionally `ResetInterface`) is decorated with `InstrumentedPsr18Client`, which covers an SDK's own client or one declared as the interface and built by discovery. A client implementing anything more is left alone, because the decorator replaces the service and would hide those interfaces from consumers. So is a client that another service type-hints by its class rather than by the interface, since that service would no longer get what it asks for: type-hint `ClientInterface` to have it traced (`traceway:doctor` lists the clients left alone). That rule skips Symfony's `Psr18Client` (also a PSR-17 factory), php-http adapters (also HTTPlug clients) and Guzzle; their requests are still traced, by the Symfony HttpClient decorator and the Guzzle middleware underneath. When a decorated PSR-18 client wraps a traced Symfony HttpClient, the inner decorator steps aside, so each request is one span.
- **Guzzle**: every `GuzzleHttp\Client` service that does not pass its own `handler` gets a handler stack with the tracing middleware. A client that builds its own stack pushes the middleware service itself:

```php
use GuzzleHttp\HandlerStack;
use Traceway\OpenTelemetryBundle\HttpClient\Guzzle\OpenTelemetryMiddleware;

$stack = HandlerStack::create();
$stack->push($retryMiddleware, 'retry');
$stack->push($tracingMiddleware, OpenTelemetryMiddleware::NAME);   // last, so it sees every attempt
$stack->unshift(OpenTelemetryMiddleware::parentContext(), OpenTelemetryMiddleware::PARENT_NAME);   // first, so every attempt keeps one parent
$client = new Client(['handler' => $stack]);
```

Push it last. Guzzle runs the first-pushed middleware outermost, so pushing the tracing middleware after your retry and redirect middlewares puts it closest to the transport, where each redirected or retried request passes through it and `http.request.resend_count` reflects Guzzle's own counters. `parentContext()`, unshifted outermost, records the context the request was sent in, so an attempt issued later, while `wait()` runs under some other span, still gets the first attempt's parent.

The stack the bundle builds for a client without its own `handler` contains Guzzle's default middlewares (redirects, but no retry), the tracing middleware and `parentContext()`. A retry middleware pushed onto that stack afterwards, through `$client->getConfig('handler')`, lands below the tracing middleware: the attempts then share one span with `http.request.resend_count` unset. For one span per retried attempt, give the client its own stack as above, with the retry middleware pushed before the tracing middleware. A Guzzle client wrapped in a traced PSR-18 adapter produces one span, not two: the PSR-18 decorator marks the request in flight and the middleware steps aside.

If wrapping one particular service causes trouble, list its id under `traces.http_client.excluded_services`. The bundle then leaves that service exactly as you defined it, in all three families and for both traces and `http.client.*` metrics, while the rest stay instrumented.
