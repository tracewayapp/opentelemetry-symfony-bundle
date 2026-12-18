# Configuration

All options are optional — the bundle works out of the box with zero configuration. Create `config/packages/open_telemetry.yaml` to customize:

```yaml
open_telemetry:
    traces:
        enabled: true
        tracer_name: 'opentelemetry-symfony'

        excluded_paths: [/health, /_profiler, /_wdt]
        record_client_ip: true                # disable for GDPR
        error_status_threshold: 500           # 400-599
        record_exception_min_status: 0        # e.g. 500 = skip recordException() for HTTP exceptions below 500 (404 bot probes); 0 = record all

        console:
            enabled: true
            excluded_commands: [cache:clear, assets:install]   # always merged with the long-running defaults below
            trace_long_running_commands: false                 # true = also trace messenger:consume(-messages)

        http_client:
            enabled: true
            excluded_hosts: []                # OTLP endpoint is auto-excluded; applies to Symfony HttpClient, PSR-18 and Guzzle
            excluded_services: []             # service ids left undecorated across Symfony HttpClient, PSR-18 and Guzzle
            psr18: true                       # decorate PSR-18 clients that implement only ClientInterface
            guzzle: true                      # traced handler stack for GuzzleHttp\Client services without their own handler

        messenger:
            enabled: true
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
            record_statements: false          # true = record SQL as db.query.text (off by default per DB semconv)
            only_with_parent: true            # false = emit DB spans even without an active parent span (pre-3.4.1 behavior, incl. messenger transport poll noise)
                                              # a long-running command's own span does not count as a parent, so worker poll queries stay suppressed
            max_spans_per_trace: 0            # e.g. 200 = after 200 DB spans in one trace further statements run untraced and the parent span gets traceway.db.spans_dropped

        cache:
            enabled: true
            excluded_pools: [cache.system, cache.validator, cache.serializer]

        propagator: w3c                       # w3c (default) | xray | w3c+xray — see [AWS X-Ray](aws-xray.md)
        id_generator: default                 # default | xray — see [AWS X-Ray](aws-xray.md)

        twig:
            enabled: true
            excluded_templates: ['@WebProfiler/', '@Debug/']

        kernel:
            enabled: false                    # true = a span per kernel event and one for the controller, see "Kernel tracing" below

    metrics:
        enabled: false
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
        autoload_enabled: false               # Toggle OTEL_PHP_AUTOLOAD_ENABLED from bundle config (Dotenv/Secrets run too late).
        use_putenv: false                     # Also write via putenv() (not thread-safe).
        resource_attributes: []               # Merged into OTEL_RESOURCE_ATTRIBUTES; bundle wins. Example: {'service.version': '%env(APP_VERSION)%'}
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
- An HTTP exception below `error_status_threshold`, such as the router's 404, does not mark its step as failed, like the request span.
- `traceway.db.spans_dropped` (see `traces.doctrine.max_spans_per_trace`) goes on the span that is active when a statement is skipped. With kernel tracing, statements run by the controller put it on the controller span, no longer on the request span; filter on any span of the trace rather than on the server span. The count covers the whole trace, so when statements are skipped in several steps, the last of them carries the total.

It is off by default because it adds five or six spans to every traced request. To find the slowest step of a route:

```
{ span.http.route = "/articles/{id}" } >> { span.kernel.event != nil } | quantile_over_time(duration, .95) by (name)
```

In dev, the profiler keeps seeing every listener: the bundle decorates `event_dispatcher` inside the profiler's own decorator.

## Environment Variables

| Variable | Example | Description |
|---|---|---|
| `OTEL_PHP_AUTOLOAD_ENABLED` | `true` | Enable SDK auto-initialization |
| `OTEL_SERVICE_NAME` | `my-symfony-app` | Service name shown in your backend |
| `OTEL_TRACES_EXPORTER` | `otlp` | Traces exporter (`otlp`, `zipkin`, `console`, `none`) |
| `OTEL_LOGS_EXPORTER` | `otlp` | Logs exporter (`otlp`, `console`, `none`) — only used when `logs.export.enabled: true` |
| `OTEL_METRICS_EXPORTER` | `otlp` | Metrics exporter (`otlp`, `console`, `none`) — only used when `metrics.enabled: true` |
| `OTEL_EXPORTER_OTLP_ENDPOINT` | `http://localhost:4318` | Collector/backend endpoint |
| `OTEL_EXPORTER_OTLP_PROTOCOL` | `http/json` | Protocol (`http/json`, `http/protobuf`, `grpc`). `grpc` is **not** included out of the box — see [gRPC transport](#grpc-transport) below. |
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
- **PSR-18**: a service whose class implements only `Psr\Http\Client\ClientInterface` (and optionally `ResetInterface`) is decorated with `InstrumentedPsr18Client`, which covers an SDK's own client or one declared as the interface and built by discovery. A client implementing anything more is left alone, because the decorator replaces the service and would hide those interfaces from consumers. That rule skips Symfony's `Psr18Client` (also a PSR-17 factory), php-http adapters (also HTTPlug clients) and Guzzle; their requests are still traced, by the Symfony HttpClient decorator and the Guzzle middleware underneath. When a decorated PSR-18 client wraps a traced Symfony HttpClient, the inner decorator steps aside, so each request is one span.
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
