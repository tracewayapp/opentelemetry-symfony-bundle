# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

Changes planned for **4.3.0** are described in the [upgrade guide and verification results](docs/4.3.md).

### Upgrade notes

Review dashboards, alerts and data retention before upgrading.

- **Messaging dashboards should use `messaging.system.name`.** Set `legacy_messaging_system: true` to temporarily emit both attribute names. Messenger now identifies supported brokers when transport stamps are present.
- **Cache keys and tags are redacted by default.** Set `traces.cache.redact_keys: false` only for pools with safe identifiers.
- **More URL credentials are redacted.** Query names such as `token`, `password`, `access_token` and `api_key` are matched case-insensitively, including PHP array syntax.

- **Statements on several tables have new names.** `SELECT shop`, the operation and the database, was the name of every JOIN; it is now `SELECT product category`, the operations and tables in order, as the semantic conventions define `db.query.summary`. It is the span name and an attribute of `db.client.operation.duration`, so both get new values. Statements on one table keep their name.
- **`db.response.status_code` is the vendor's error number** on MySQL, MariaDB, SQLite, SQL Server, Oracle and Db2: `1062` where it was `23000`. PostgreSQL keeps SQLSTATE.
- **Console arguments are redacted.** `process.command_args` holds `--password=REDACTED` where it held the password. `traces.console.record_arguments: true` brings the values back.
- **Messenger spans and `messaging.process.duration` include the application's middleware**, such as `doctrine_transaction`: they get longer, contain the queries of the flush, and fail when it does.
- **`http.server.request.duration` covers sending the response**, as the request span does, and both start at `REQUEST_TIME_FLOAT`. Work of `kernel.terminate` listeners no longer counts for either.
- **Applications served below a path** (`/shop`, or a trusted `X-Forwarded-Prefix`) report it in `url.path` and `http.route`.
- **A cancelled HTTP client request is no error** any more, and one nobody read is recorded with its real outcome.
- **Scheduled tasks are named after what runs**: `process SyncStock` where every `#[AsCronTask]` service was `process ServiceCallMessage`.
- **The bucket layout of `db.client.operation.duration` changed**: 0.0025, 0.025, 0.25 and 2.5 s were added.
- **More spans**: tag-aware cache pools, failed connections, and statements that fail while being prepared; and those of Symfony AI, when `symfony/ai-bundle` is installed.
- **Cache operations outside a request, command or message are not traced** any more: a worker that keeps its schedule in a cache exported a trace of one span per poll. `traces.cache.only_with_parent: false` brings them back.
- **`network.protocol.version` is left out for versions that do not exist** (`HTTP/1.37`), and `network.peer.address` with `record_client_ip: false`.
- **What a cache miss runs is below the cache span.** A query in the callback of `cache.get` was a sibling of the cache span; it is its child now. With `traces.cache.min_duration_ms` set it still is a sibling, since the span is only created once the read is over.
- **SQL longer than 16384 bytes is cut** in `db.query.text`. `traces.doctrine.max_statement_length` moves the limit, and `0` removes it.
- **A redispatched schedule has `messaging.operation.name: redispatch`**, as its span name says. It was `process`.
- **A sampler you built yourself** that keeps spans below a parent it dropped has to be set as `traces.sampler`. Otherwise queries, cache reads, templates and kernel events below a dropped span are no longer offered to it. The SDK's own samplers never keep such spans.

### Added

- **Request diagnostics and profiling** with a rate-limited secret header, bounded sanitized SQL events, optional cache, kernel and AI detail, and optional Excimer wall or CPU profiles linked to traces in Pyroscope.
- **Instrumentation controls** for per-request span limits, health counters, root sampling voters and Symfony services that enrich or name spans.
- **Messenger metadata** for RabbitMQ, Redis, SQS and Doctrine, elapsed time since dispatch, optional consumer ID and RabbitMQ routing keys.
- **Optional PSR-6 tracing** and a switch to keep fast misses when a cache duration threshold is set.
- **FrankenPHP worker tests, exporter benchmarks and a local Grafana demo** in [the end-to-end harness](e2e/README.md).

- **Kernel tracing** (`traces.kernel`, default off) — the request span is split into the steps of the HTTP kernel: an INTERNAL span per `kernel.request`, `kernel.controller`, `kernel.controller_arguments`, `kernel.view`, `kernel.response` and `kernel.exception`, with a `kernel.event` attribute, and one for the controller, named after it (`ArticleController::show`) with `code.function.name`. The controller span is active while the controller runs, so its queries and HTTP calls are grouped under it. `kernel.request`'s span is created when the event ends, since the request span is started by one of its listeners; spans its listeners open stay under the request span. A step an exception escaped from is failed only when the request is, so a 404 from the router, a 403 from the firewall or an exception turned into a 409 leaves it unset; the exception itself is recorded once, on the request span. The bundle decorates `event_dispatcher` inside the profiler's decorator, so the profiler keeps seeing every listener. With it enabled, `traceway.db.spans_dropped` lands on the span active when statements are skipped, usually the controller span rather than the request span. On Symfony 8.2, the decorator forwards the shutdown-only `kernel.reset` call (`shutdown()`) to the dispatcher it wraps, so the compiled dispatcher still releases its listeners on kernel shutdown. See [Kernel tracing](docs/configuration.md#kernel-tracing).
- **Traces are exported once the response is sent** (`traces.flush`, default on), and when a Messenger worker runs out of messages; logs follow the same rule in workers. The SDK's batch processor has no timer in PHP: in FrankenPHP, RoadRunner and Swoole it exported from a span of a later request, whose user waited for it, and an idle consumer kept its last spans until the next message.
- **Symfony AI** (`traces.ai`, on when `symfony/ai-bundle` 1.0 is installed) — a CLIENT span per model call with model, token usage, finish reason and, for streamed answers, the time to the first chunk; INTERNAL spans for agents and the tools they call. In the GenAI conventions 0.1.0. Prompts and answers require explicit consent through `traces.ai.record_content` or authorized diagnostics with `capture_ai_content`. `metrics.ai` adds token counts and durations. See [Symfony AI](docs/configuration.md#symfony-ai).
- **Links to the trace** — the web profiler shows the trace of each request, with a link when `traces.trace_url` is set, and Twig gets `trace_id()`, `trace_url()` and `trace_meta()`.
- **What statements and cache reads add up to**, on the request, command or message span: `traceway.db.query.count`, `traceway.db.query.duration`, `traceway.cache.hits` and `traceway.cache.misses`. `traces.doctrine.min_duration_ms` and `traces.cache.min_duration_ms` keep the fast ones from getting a span of their own.
- **`traces.span_processors` and `traces.sampler`** put your own services into the SDK.
- **`TraceStamp`** names the span of a single message, and decides whether it continues the trace it was dispatched in or links to it.
- **`traces.http_client.propagate_to`** limits which hosts receive the trace context and baggage.
- **`traces.redacted_query_parameters`** adds to the query parameters whose values are not recorded.
- **`traces.doctrine.propagate_context`** (default off) appends the trace context to each statement as a comment, for the logs and tools of the database.
- **`traces.doctrine.max_statement_length`** (16384 bytes) cuts the statements `record_statements` would record whole: a bulk `INSERT` or an `IN` list of thousands was megabytes on one span.
- **Outage protection** (`sdk.outage_protection`, default off) — a collector that does not answer costs every request the export timeout, 10 s by default, and 40 s with SDK releases that retry three times. With this on, the first failed export pauses all exports to that collector for `cooldown` seconds, across PHP processes; then one of them finds out whether it is back. A wrong token or path (401, 403, 404) pauses them as well, since every export would fail and log the same way; only a refused payload (400, 413, 422) does not. See [When the collector is down](docs/configuration.md#when-the-collector-is-down).
- **`user.id` on the request span** (`traces.record_user_id`, default off), from Symfony Security, without forcing a lazy firewall to authenticate.
- **HTTP header capture** (`traces.captured_request_headers` / `captured_response_headers`, and the same under `traces.http_client`) as `http.request.header.*` and `http.response.header.*`. Credentials are recorded as `REDACTED`.
- **`traces.doctrine.record_statements: sanitized`** records SQL with string and number literals replaced by `?` and comments dropped.
- **Trace context through Symfony 8.2's `InteropSerializer`**, as plain `traceparent`/`tracestate` headers, which consumers in other languages can continue.
- **`messenger.retry_count`** on consumer spans, `db.stored_procedure.name` for `CALL` and `EXEC`, `scheduler.task.name` on scheduler spans.

### Changed

- **Semantic conventions 1.46.0** (was 1.38.0). Messaging uses `messaging.system.name` by default.
- **SQL is parsed once per statement**, by a tokenizer that takes about 13 µs for a 60-column `SELECT` (was about 50 µs) and 20 µs for a 10,000-item `IN` list (was about 2 ms).
- **Less work when nothing is recorded.** A page with 30 queries, 50 templates and 20 cache reads costs 0.14 ms in a request the sampler left out (was 0.51 ms), and 0.09 ms with the SDK disabled (was 0.19 ms).
- `monolog/monolog` below 3.0 is declared as a conflict: it already failed with a fatal error.

### Security

- **Credentials in exception messages are redacted.** `url.full` hid the password and signature of a URL, while the exception on the same span quoted it in full. The same goes for exported logs, for the arguments of a failed `RunCommandMessage` or `RunProcessMessage`, and for the endpoints `traceway:doctor` prints.
- **A malformed `baggage` header no longer makes outgoing requests fail.** Anybody could send one that the SDK turned into an invalid header, which every HTTP client refused.
- **Clients cannot choose `http.route` or the protocol version**, and with them create metric series without end: `/%73hop/…` was reported as a route of its own.
- **`record_client_ip: false` also leaves out `network.peer.address`.**
- **`excluded_hosts` recognises a host given as `base_uri`.**
- **CI jobs run with a read-only token.**

### Fixed

- HTTP spans keep user agents, captured header values and `traceway.distributed_trace_id` as OTLP strings even when a header contains invalid UTF-8. The original HTTP headers stay unchanged.
- **`OTEL_PHP_AUTOLOAD_ENABLED=true` in `.env` starts the SDK.** That is where the README and the Flex recipe put it, but the SDK looks for it before Symfony reads `.env`, so no telemetry left the application, and `sdk.autoload_enabled: true` did not help.
- **`HttpClient::stream()` no longer hides transport errors from the application.** A loop that did not inspect the chunks got no exception for a failed request. Idle timeouts while streaming are no longer recorded as failures.
- **Streamed responses stay in the trace.** The callback of a `StreamedResponse` runs inside the request span, so its queries and HTTP calls are children of it; they each started a trace of their own, or were dropped.
- **Spans survive an abrupt end** — `exit()`, a fatal error, and a client that disconnects while a response is streamed no longer lose the request, command or message span. Fatal errors mark it as failed. Running out of memory usually exports it too, unless too little is left for Symfony's own error handler.
- **An exception with invalid UTF-8 in its message no longer costs the whole export**, including the spans of other requests.
- **A scope the application forgot to detach no longer catches the following requests** of a worker.
- **Cache pools with `early_expiration_message_bus` work.** They failed with a fatal error; they are left untraced, since Symfony has to find the very pool it registered.
- **`dbname: 2024`**, a number in YAML, no longer throws a `TypeError`.
- **A Twig template that throws no longer breaks the trace.** Its span was never exported, and in debug mode the request span was lost too and later `kernel.terminate` listeners did not run.
- **Batch handlers** — each message has its own outcome, a rejected one is recorded as failed, the batch links to its messages with `messaging.batch.message_count`, and messages are counted once.
- **Messages with a `DispatchAfterCurrentBusStamp`, and scheduled ones redispatched to another transport, stay in the trace** they were dispatched in.
- **A handler that fails in-process is no failed send** in `messaging.client.operation.duration`.
- **Tag-aware cache pools are traced.** `cache.app.taggable` and pools with `tags: true` produced no spans.
- **`doctrine.max_spans_per_trace` is per trace**, not per connection.
- **Quoted, schema-qualified tables** (`"public"."users"`, `[dbo].[Users]`) are no longer reported as the schema.
- **Database identity** — MariaDB is recognised on replica connections, a custom `driver_class` by its driver, and `server.address` is the socket path when `unix_socket` is set.
- **`sdk.resource_attributes` and `sdk.exporter_otlp_headers` accept any scalar.** `service.version: 1.2` threw a `TypeError` at boot; null values, from an unset variable, are skipped.
- **X-Ray** — `OTEL_SDK_DISABLED=true` is honoured with `id_generator: xray`, and `propagator: w3c+xray` propagates `baggage` as `w3c` does.
- **Exported logs have their placeholders filled in**: `Matched route "home".` instead of `Matched route "{route}".`
- **Sub-requests** — an excluded page no longer exports a trace for each controller it embeds, a fragment that fails is marked as failed, and the rendered error page is no error of its own.
- **A cancelled Guzzle request ends its span.**
- **`traceway:doctor`** sends an empty export with your headers instead of an anonymous `HEAD`, and reports refused credentials, wrong paths and unsupported protocols. It no longer accepts the samplers `xray` and `jaeger_remote`, which the PHP SDK does not have, or an exporter whose package is missing; an unset endpoint is no error, since the SDK has a default.
- **Symfony 8.2** — cache pools are told about the shutdown, so they close their connections, and a redispatched schedule stays in the trace of its run.
- **A PSR-18 client that another service type-hints by its class is left undecorated.** The decorator replaced the service, so `__construct(private AcmeClient $client)`, the usual way to autowire one, failed with a `TypeError` once the bundle was installed. Type-hint `Psr\Http\Client\ClientInterface` to have such a client traced; `traceway:doctor` names the clients it left alone and who asks for them.
- **A malformed `OTEL_RESOURCE_ATTRIBUTES` or `OTEL_EXPORTER_OTLP_HEADERS` no longer fails every request** when `sdk.resource_attributes` or `sdk.exporter_otlp_headers` is set. The value is ignored with a warning, as the SDK does by itself.
- **Scheduled tasks that run in the scheduler worker are named `process`, not `redispatch`**, on Symfony 8.2 with `scheduler.use_messenger_routing`. Every scheduled message carries the redispatch stamp there; only one a sender takes is renamed, and its `messaging.operation.name` follows.
- **A template span an exception cut short carries `error.type`**, as every span with an error status should.
- **`traceway:doctor`** warns about an `OTEL_SERVICE_NAME` that is still a placeholder such as `%project_name%`, and no longer says `ext-protobuf` is not needed with `http/json`: the SDK serializes that protocol through the protobuf library too, about 30 times slower without the extension. [docs/performance.md](docs/performance.md) has the measurements.

### CI

- **Symfony 8.2 is tested** on PHP 8.5.
- **Everything the bundle emits is checked against the semantic conventions** with OpenTelemetry's Weaver (`e2e/conformance`).
- **The e2e app runs with `traces.kernel` enabled.** The controller span must arrive, and carries `traceway.db.spans_dropped`.
- **The e2e and conformance jobs also run with `ext-protobuf`**, the serializer most production setups should use.
- **`e2e/failures.sh`** runs the application where nothing listens for telemetry, against a collector that never answers, and with a malformed `OTEL_RESOURCE_ATTRIBUTES`. It needs no Docker.
- **The conformance check covers a scheduled task**, and the soak test a kernel that is rebuilt for every request, as Symfony 8.2 does with `FRANKENPHP_RESET_KERNEL`.
- **`e2e/` is left out of release archives.**

## [4.2.1] - 2026-12-18

### Fixed

- **Kernel shutdown no longer fatals on Symfony 8.2 after sending mail** — Symfony 8.2 tags `mailer.transports` with a shutdown-only `kernel.reset` that calls `close()`, and the tag transfers onto the outermost decorator, so shutdown called the missing `close()` (`Call to undefined method ...TraceableTransports::close()`) whenever the transports had been used, which is every `KernelTestCase` that sends mail. `TraceableTransports` and `MeteredTransports` now implement `close()` and forward it to the transport they wrap when it has one, as `Transports::close()` does. ([#77](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues/77))

## [4.2.0] - 2026-11-22

### Added

- **Messenger middleware on every bus** (`traces.messenger.all_buses` and `metrics.messenger.all_buses`, default off) — the tracing and metrics middlewares go on every message bus instead of the default one only, so a command or event bus no longer has to list them by hand. They take the same position as on the default bus — before `send_message`/`handle_message`, or last when the bus has neither — and a bus that lists one in its own middleware config keeps it where it is.

### Fixed

- **Localized routes resolve from the warmed route map.** The matcher reports their base name in `_route` while the map keys them `<name>.<locale>`, so every such request rebuilt the route collection and reported a near-literal URL as `http.route`.

## [4.1.0] - 2026-10-18

### Upgrade notes

Nothing breaks on upgrade, but four things change what reaches your backend:

- **More outgoing spans if you use Guzzle or plain PSR-18 clients.** Both are now traced, and metered when `metrics.http_client` is on, by default. Every call an SDK makes through Guzzle becomes a CLIENT span. Turn either family off with `traces.http_client.guzzle: false` or `traces.http_client.psr18: false`, or skip single services with `traces.http_client.excluded_services`.
- **A retried request is several spans.** Under Symfony's `retry_failed` and Guzzle's retry or redirect middleware, each attempt is its own span with `http.request.resend_count`, where a Symfony retry used to be one span with the final status. Volume grows only by the number of retries.
- **`url.full` is the URL actually sent.** A Symfony request made with a URI template or through a scoped client's `base_uri` used to record the unexpanded template or the relative path; it now records the expanded, absolute URL. On Symfony 6.4 a scoped client's request that fails before any response still records the relative URL.
- **`http.client.*` metrics on Symfony HttpClient count each retry attempt.** They used to measure a retried request once, from the outside; now every client family measures per attempt, matching its spans. Without `retry_failed` nothing changes.

`bin/console traceway:doctor` lists, under `http_client_instrumentation`, exactly which client services the bundle instrumented in your container.

### Added

- **PSR-18 client tracing** (`traces.http_client.psr18`, default on) — PSR-18 client services whose class implements only `Psr\Http\Client\ClientInterface` (and optionally `ResetInterface`) are decorated with `HttpClient\Psr\InstrumentedPsr18Client`. Clients with more interfaces are not decorated, since replacing them would hide those interfaces from consumers: Symfony's `Psr18Client` is also a PSR-17 factory, php-http adapters are HTTPlug clients, Guzzle is `GuzzleHttp\ClientInterface`. Their transports are traced already. When a decorated client wraps a traced Symfony HttpClient, the inner decorators step aside, so a request is one span and one measurement. Same CLIENT span attributes, status rules, `url.full` redaction, host exclusions and W3C propagation as the Symfony HttpClient decorator, from a shared `RequestTracer`.
- **Guzzle tracing** (`traces.http_client.guzzle`, default on) — `HttpClient\Guzzle\OpenTelemetryMiddleware` is registered as a public service and pushed onto a handler stack given to every `GuzzleHttp\Client` service that does not configure its own `handler`. It sits closest to the transport, so a redirect, or a retry middleware pushed above it, produces one span per attempt with `http.request.resend_count` taken from Guzzle's own counters, which is the per-attempt model the HTTP conventions describe. A second middleware, `OpenTelemetryMiddleware::parentContext()`, sits outermost and records the context the request was sent in, so an attempt issued later, during `wait()` under another span, keeps the first attempt's parent. The bundle's stack has no retry middleware: one pushed onto it afterwards lands below the tracing middleware and its attempts share one span, so a client that retries should build its own stack as `docs/configuration.md` shows. `network.peer.address` and `network.peer.port` come from the curl handler's transfer stats, through an `on_stats` callback that still calls the application's own. A Guzzle client wrapped in a traced PSR-18 adapter yields one span, not two. Pure PHP, no extension: this is the reach the C-extension auto-instrumentation had over the bundle.
- **One span per attempt for Symfony HttpClient retries, with `http.request.resend_count`.** The tracing decorator used to be the outermost layer around `http_client` and each scoped client (priority −16), outside `RetryableHttpClient`, so a request retried under `retry_failed` was a single span carrying only the final status. It now sits at priority 64, closest to the transport and inside the retry wrapper on every supported Symfony release (retry is at 25, or 10 on 6.4), so each attempt is its own span, as the HTTP conventions describe. A `ResendCountingHttpClient` at −16, outside the retry wrapper, puts a counter in the request's `extra` options that every attempt reuses, and the inner span reads it. The counter also carries the context the request was made in, so a retry issued while the response is read under another span still has the first attempt's parent. On Symfony 7.4 and later, scoped clients are built on the transport and decorated like `http_client`, so the tracer sits inside `ScopingHttpClient` and `UriTemplateHttpClient` and `url.full` is the URL actually sent, where a templated request used to record the unexpanded template. On 6.4 a scoped client is itself a `ScopingHttpClient` and every decorator wraps it from outside: `url.full` still ends up absolute from the effective URL once the response arrives, but a request that fails before any response keeps the relative URL. A retried request now yields several spans: dashboards counting outgoing requests per trace will see each attempt. `http.client.*` metrics move inside the retry wrapper too (priority 60) and measure each attempt.
- **`http.client.*` metrics for Guzzle and PSR-18 clients.** With `metrics.http_client` on, the Guzzle middleware and the PSR-18 decorator record `http.client.request.duration`, `http.client.request.body.size` and `http.client.response.body.size` with the same attributes and buckets as Symfony HttpClient, from a shared `HttpClient\Psr\RequestMeter` service honouring `metrics.http_client.excluded_hosts`. Both meters record attribute keys in sorted order, because the PHP SDK keys a metric stream by attribute order as well as content: without it, the same request through Symfony HttpClient and through Guzzle opened two series with identical attributes in one export. Tracing and metering are decided independently, and a Guzzle client or a Symfony HttpClient inside a decorated PSR-18 client is measured once, by the PSR-18 decorator.
- **`metrics.temporality`** (default unset, which changes nothing) — sets `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE` at boot unless the environment already does. `auto` selects delta wherever PHP rebuilds the SDK for every request (PHP-FPM, CGI, mod_php, LiteSpeed, the built-in server, FrankenPHP outside worker mode), where cumulative totals live for one request and cannot be summed into a series, and keeps the SDK default in long-lived processes. The SDK reads the preference when it first builds the meter provider, so the option works with `OTEL_PHP_AUTOLOAD_ENABLED` as well as `sdk.enabled`. `traceway:doctor` reports `auto` as resolved at runtime and recommends it.
- **`traceway:doctor` check `http_client_instrumentation`** — reports, per client family, the service ids the compiler passes instrumented in this container, plus any `excluded_services`. Informational: it makes the effect of an upgrade visible without reading the container dump.
- **`traces.http_client.excluded_services`** — service ids the bundle leaves undecorated across all three client families: no tracing or metrics decorator on a Symfony HttpClient, no PSR-18 decorator, no traced handler stack on a Guzzle client. An escape hatch for one service that misbehaves when wrapped, without turning a whole family off.
- **`traceway:doctor` check `contrib_instrumentation_overlap`** — warns when an `opentelemetry-php-contrib` auto-instrumentation duplicates telemetry the bundle already records (Symfony, Guzzle, PSR-18, HTTPlug async, curl, Doctrine, PDO, mysqli, PostgreSQL, PSR-6, PSR-16, PSR-3), but only when `ext-opentelemetry` is loaded, the package is installed, its instrumentation is not already listed in `OTEL_PHP_DISABLED_INSTRUMENTATIONS`, and the matching bundle feature is on. The remediation prints the full `OTEL_PHP_DISABLED_INSTRUMENTATIONS` value to set, keeping entries already there. The `opentelemetry_extension_conflict` check is now informational and defers the conflict analysis to it.

### Fixed

- **The request scope can no longer outlive its request.** The server span's context scope was detached only on `kernel.finish_request`. Symfony 8.1.0 skipped that event (and `kernel.response`) whenever an exception listener answered with a response, as Security does when it redirects an anonymous user to the login page; the scope then stayed active, and in a worker runtime every later request was parented under the stale span. `kernel.terminate` now detaches a scope that `kernel.finish_request` left behind, whatever skipped it, and fills in the response status that `kernel.response` never delivered. A sub-request scope left open the same way, above the main one, is detached and its span ended first, since scopes nest. The metrics subscriber gets the same fallback, ordered ahead of the metrics flush so the request is exported with itself, not with the next one: such a request is still measured, and `http.server.active_requests` comes back down instead of staying one too high for the life of the worker. Found running the bundle inside the Symfony Demo application; Symfony 8.1.8 fixes the kernel side.

- **Resetting services detaches the scope of a request that was freed before it ended.** The server subscriber kept each request's scope only in a `WeakMap` keyed by the request. When a worker dropped an aborted request before resetting services, the entry went with it, `reset()` found nothing to detach, and the next request without a `traceparent` header was parented under the dead span. Open scopes are now also held by the subscriber and drained newest first on reset. The metrics subscriber likewise holds every request it counted in `http.server.active_requests` and decrements those that never finished when services are reset, where the gauge used to stay one too high per aborted request.

- **SQLite connections no longer report `server.address: localhost`.** DBAL's DSN parser turns `sqlite:///path` into host `localhost`, and the bundle copied it onto every DB span and onto `db.client.operation.duration`. SQLite runs in-process and has no server, so `server.address` and `server.port` are now left out for it, which is what the database conventions describe for an embedded database.

### Changed

- **Services have `open_telemetry.*` ids and explicit definitions**, as Symfony's bundle guide asks. Every service the bundle registers is now defined under an `open_telemetry.` id with its arguments and tags written out, and nothing relies on autowiring or autoconfiguration. Each class name stays an alias of its service, so references by class name, constructor injection by class or interface, and decoration by class name keep working. Two things change in the container dump: the Monolog handler's id is `open_telemetry.logs.handler`, and the inner ids of the mailer decorators follow the new ids. Custom doctor checks are now tagged by autoconfiguration, as `docs/doctor.md` already promised: implementing `CheckInterface` in an autoconfigured service is enough.
- **`messenger_middleware` no longer warns when symfony/messenger is absent.** Messenger tracing is on by default, so every application without Messenger saw a warning about configuration it never wrote; the check now reports skipped, like the other subsystems that have nothing to instrument. Found running the bundle inside the Symfony Demo application.
- **`metrics_temporality` leads with delta, and per-worker identity is no longer an unqualified pass.** Under PHP-FPM every request is a process, so a per-process `service.instance.id` creates a new series per request, which the check used to report as OK. It is now informational and names the PHP-FPM caveat, and the warning recommends delta first: it is correct under FPM and workers alike, while identity is the cumulative alternative for long-lived workers only.

### CI

- **PHPStan runs against both Guzzle 7 and Guzzle 8.** Their promise libraries type `PromiseInterface` differently (plain in promises 2, generic in promises 3), and a single run only ever sees the newest.
- **Worker soak test (`tests/Soak`, group `soak`).** Serves 600 requests in one process with every instrumentation on and resets services between them, as RoadRunner or FrankenPHP do. It fails if any request's span set differs from the expected twelve spans, if a context scope is left open, if a log call exports anything but one record, if a metric counts an operation more than once, or if memory grows by more than 32 bytes per request after warm-up. A deliberately injected 200-byte leak fails it.
- **The e2e scenario covers Guzzle and the Doctrine span cap.** A real Guzzle request to the collector arrives as a CLIENT span with the real 404, and 22 statements under `max_spans_per_trace: 5` arrive as exactly 5 database spans with `traceway.db.spans_dropped = 17` on the server span.
- **Client parity test.** The same requests (success, 404, 503, an unknown method, and a retried request) through Symfony HttpClient, Guzzle and PSR-18 must produce identical span names, statuses, span attributes and metric attributes, with a real peer in play, and must land in one metric stream per attribute set, so the three implementations of one convention cannot drift apart unnoticed. Removing Guzzle's peer recording fails it on exactly the missing `network.peer.*`.
- **Log export severity pinned.** Every Monolog level is held to its Logs Data Model SeverityNumber, its original SeverityText and an ObservedTimestamp.
- **Test coverage is 95.5% and held at 95%.** New tests cover the doctor's TCP probe against a real socket, the Symfony response lifecycle (streams, abandoned and cancelled responses, mid-body transport errors, `base_uri`), console re-runs and orphan spans, SQL comments, quotes and derived tables, protocol versions, the known-methods override, namespaced tag-aware pools, the doctor's option validation and the mailer metrics wiring. `codecov.yml` fails the status below 95%. The DBAL 3 compatibility classes are excluded from the measurement because they cannot load next to DBAL 4; their tests run in the DBAL 3 job.
- **Dependabot widens Composer ranges instead of raising their floor.** Without a committed lock file it otherwise proposed `guzzlehttp/guzzle: ^8.2` in place of `^7.4`, which would have dropped Guzzle 7 silently.

## [4.0.0] - 2026-10-07

The one breaking change is the removal of the deprecated database attribute names; see [UPGRADE-4.0.md](UPGRADE-4.0.md). Flat v1 config keys stay accepted.

### Added

- **`traces.doctrine.max_spans_per_trace`** (default `0`, unlimited) — a cap on the DB spans one trace may carry. A handler that runs thousands of single-row statements in a loop emitted one CLIENT span per statement, which dominated ingest volume while saying nothing a count would not; past the cap the statements still run, untraced, and the active parent span gets `traceway.db.spans_dropped` with the number skipped. The budget is shared by every connection and prepared statement of a DBAL driver, tracks only the active trace, and resets when a new trace starts, so a long-running worker holds constant state.
- **`traces.messenger.excluded_messages`** — message classes (parent classes and interfaces match too) skipped on both the dispatch and the consume path, mirroring `console.excluded_commands` and `metrics.messenger.excluded_queues`. With `doctrine.only_with_parent` the handler's queries have no parent and stay untraced as well, so one noisy batch job can be removed from tracing without touching the rest.

### Removed

- **The deprecated database attribute names.** `db.system`, `db.operation`, `db.name` and `db.statement` were dual-emitted next to their stable replacements (`db.system.name`, `db.operation.name`, `db.namespace`, `db.query.text`) as a migration aid since 3.0. Each repeats a value already on the span, and `db.statement` repeats the whole SQL text, so with `record_statements: true` every DB span was twice its necessary size on the wire and in storage. The database conventions are stable, and the [semconv migration guide](https://opentelemetry.io/docs/specs/semconv/non-normative/db-migration/) names a major release as the point to drop the old names, so 4.0 emits the stable names only. Dashboards and alerts that still query the old keys need the four renames in [UPGRADE-4.0.md](UPGRADE-4.0.md). `DbSystemResolver::legacyValue()` is removed with them.

### Changed

- **HTTP client spans no longer carry `url.path`.** The attribute belongs to the HTTP server span conventions; on a CLIENT span it repeated part of `url.full`, which is Required and already present. Dashboards that filtered client spans on `url.path` should filter on `url.full` instead.
- **HTTP client instrumentation audited against the current HTTP span and metric conventions.** Required (`http.request.method`, `server.address`, `server.port`, `url.full`), Conditionally Required (`http.response.status_code` on every path that received one, `error.type`, `http.request.method_original`) and Recommended (`network.peer.address`/`port`, `network.protocol.version`) attributes, the CLIENT status rule for 4xx and 5xx, `url.full` credential and query redaction, default-port inference and the Stable duration bucket advisory all check out; `url.path` above was the one deviation found. `http.request.resend_count` remains the documented gap.
- **The instrumentation-scope schema URL now says 1.38.0**, the release whose attribute names the bundle emits. It was taken from `TraceAttributes::SCHEMA_URL`, a constant on the deprecated root-level class of `open-telemetry/sem-conv` that is frozen at `1.32.0` while the stable `Attributes\*` classes the bundle uses follow 1.38. A span carrying `db.system.name` or `db.query.summary` under a 1.32 schema URL told a schema-aware backend the wrong thing. The URL is now built from `SemConv\Version::VERSION_1_38_0`, `docs/semantic-conventions.md` names the release, and a test holds the value so a future bump is a deliberate step that re-runs the conformance audit.
- **`docs/performance.md`** gained a section on keeping span and metric volume in check, including why DB metrics under PHP-FPM produce one series per worker and how to avoid it.

## [3.6.0] - 2026-09-09

### Added

- **`metrics.flush`** — exports accumulated measurements from the application lifecycle, which is what makes metrics work at all in worker runtimes (FrankenPHP, RoadRunner, Swoole). Spans and log records are pushed by their batch processors, which reconsider their schedule inside `BatchSpanProcessor::onEnd()` and `BatchLogRecordProcessor::onEmit()` on every item produced; a metric data point is an update to a running aggregation, not an event that ends, so the SDK collects it only on `MeterProvider::forceFlush()` or `::shutdown()` — and the only trigger it registers is a shutdown hook. Per-request runtimes reach that hook constantly and never notice. A worker reaches it when it is recycled, so until then the application emits traces and logs normally while its metrics stay in memory, with no error anywhere to explain it. `MetricFlusher` now exports on `kernel.terminate`, `console.terminate` and `WorkerRunningEvent` — the last because a Messenger consumer runs for hours and `console.terminate` fires only when it stops. Enabled by default whenever `metrics.enabled` is true, and free on runtimes that do not need it: the first flush in a process is skipped, so a process that ends there — every PHP-FPM request, every one-shot command — is still served by the shutdown hook alone, with no second copy of the same cumulative state. Only a process that reaches a second flush is one the hook will not serve in time, which needs no detection of the runtime in use. ([#70](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/70))
- **`metrics.flush.interval`** (unset by default, following `OTEL_METRIC_EXPORT_INTERVAL` and the SDK's default for it, 60 s) — the minimum spacing between exports, and the reason the flush is safe to enable. Each export carries the whole cumulative state, so its size follows the number of attribute combinations a worker has accumulated rather than the number of requests since the last export: flushing per request multiplies volume without carrying more information and can fill a collector's queue until it drops data. Skipping an export costs nothing, since cumulative instruments carry their totals into the next one. `0` exports on every hook. ([#70](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/70))
- **`traceway:doctor` checks metric temporality against the producer model** — cumulative temporality assumes one long-lived owner per time series, which is the opposite of what PHP provides: a process per request under FPM, several independent workers side by side otherwise. Without `service.instance.id` those producers share a series identity and overwrite each other's totals, and nothing fails while the numbers stop meaning anything. The new `metrics_temporality` check warns on that combination and names both remedies, since which one applies depends on a runtime a console command cannot observe: give each worker an identity, or switch to delta temporality, where summing across producers is the intended semantics and no identity is needed. Identity is accepted from either source the SDK reads it from — `service_instance` in `OTEL_PHP_DETECTORS`, or `service.instance.id` in `OTEL_RESOURCE_ATTRIBUTES`, which is how an orchestrator injects a pod or task name and how this bundle passes `sdk.resource_attributes` on. `lowmemory` temporality is recognised as its own case rather than treated as cumulative: the PHP exporter maps it to no preference, leaving every synchronous instrument — all this bundle records — on delta. ([#70](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/70))

### Changed

- **The route-template dump is written through `ConfigCache`** instead of `file_put_contents()`, mirroring `FrameworkBundle\Routing\Router::warmUp()`: the write is atomic (temp file + rename), so no request can `require` a half-written dump mid-deploy, and a `.meta` file next to it records the routing resources. The write is deliberately unconditional rather than gated on `ConfigCacheFactory`'s freshness check — outside debug `ConfigCache::isFresh()` treats any existing file as fresh, which would leave the previous deploy's map in place when `cache:warmup` runs over an already warm cache dir. Entries are `ksort()`ed, making the dump reproducible across builds. ([#69](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/69))
- **In debug the dump is validated before it is trusted** — `RouteTemplateResolver` checks it against the routing resources recorded in the `.meta` file and falls back to the router (which rebuilds itself) when a route was edited without the container being rebuilt, so a stale `http.route` no longer reaches telemetry in dev. Outside debug nothing is checked: the deploy re-runs the warmer. The check is memoized per process by Symfony's `SelfCheckingResourceChecker`, so a long-running dev worker keeps its verdict until it restarts — the same limitation the framework's own config caches have. ([#69](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/69))
- **The dump's location and format moved to `Routing\RouteTemplateCacheFile`**, shared by the warmer that writes it and the resolver that reads it; a corrupted or non-`array` dump now loads as `null` instead of reaching the resolver. `RouteTemplateCacheWarmer::CACHE_FILE` still resolves to the same file name and is deprecated in favor of `RouteTemplateCacheFile::FILE_NAME`. ([#69](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/69))

## [3.5.0] - 2026-08-25

### Added

- **`traces.console.trace_long_running_commands`** — opt in to tracing `messenger:consume` / `messenger:consume-messages`, which are excluded by default. Default `false`.
- **`logs.export.excluded_channels`** — Monolog channels dropped before export (e.g. `[deprecation, php]`), so framework diagnostics don't consume log storage. The handler declines them in `isHandling()`, so nothing is formatted or emitted. Default `[]` exports every channel, preserving existing behavior.
- **`traceway:doctor` checks `zend.assertions`** — with assertions enabled, OTel's `Context::activate()` wraps every scope in a `DebugScope` that captures a `debug_backtrace()` per span activation. The new `debug_scopes` check warns when assertions are on outside debug mode and `OTEL_PHP_DEBUG_SCOPES_DISABLED` is unset; in debug it passes, since `DebugScope` is doing useful work there.

### Changed

- **`traces.console.excluded_commands` now extends the built-in defaults instead of replacing them.** **Behavior change**: Symfony array config replaces defaults, so `excluded_commands: [cache:clear]` silently dropped `messenger:consume` and `messenger:consume-messages` and gave the worker a console root span open for the life of the process — every idle transport poll (`BEGIN`/`SELECT messenger_messages`/`COMMIT`) recorded under it. The user list is now unioned with the long-running defaults; set `trace_long_running_commands: true` to trace those commands deliberately.
- **`traces.doctrine.only_with_parent` no longer treats a long-running command's own span as a parent** — the guard checked only "is a span active", so a traced `messenger:consume` re-enabled exactly the poll-loop spans the option exists to suppress. Queries nested inside a message handler (or any child span) are unaffected.
- **The bundle sets `OTEL_PHP_DEBUG_SCOPES_DISABLED` at boot** when `zend.assertions=1` and `kernel.debug` is false, unless the variable is already set. Applies regardless of `sdk.enabled`, since the cost is incurred by any app whose spans get activated.

## [3.4.1] - 2026-08-24

### Changed

- **`traces.doctrine.only_with_parent` now defaults to `true`** — orphan DB root spans are suppressed out of the box. **Behavior change**: if you relied on standalone DB spans from untraced contexts (custom daemons, cron scripts without console tracing), set `traces.doctrine.only_with_parent: false` to restore the previous behavior.

## [3.4.0] - 2026-08-24

### Added

- **`traces.doctrine.only_with_parent`** — when `true`, DB spans are only created while an active parent span exists, suppressing orphan root spans from untraced contexts. The main offender is the doctrine Messenger transport poll loop: with `messenger:consume` excluded from console tracing (the default), every idle poll emits a `BEGIN`/`SELECT messenger_messages`/`COMMIT` root-span triple plus periodic redelivery `UPDATE`s — hundreds of thousands of spans per worker per week. Mirrors `requireParentSpan` from the OTel JS instrumentations; DB spans inside traced HTTP requests, console commands, and message handling are unaffected (their spans are active in context), and Doctrine *metrics* keep recording regardless. Default `false` preserves existing behavior.

## [3.3.0] - 2026-08-24

### Added

- **`logs.export.excluded_http_codes`** — log records whose context exception is an `HttpExceptionInterface` with a listed status code (e.g. `[404, 405]`) are dropped instead of exported, silencing bot-probe noise (`/.env`, `/wp-login.php`, …) without the buffering semantics of the `fingers_crossed` workaround: continuous export at `logs.export.level` is kept for everything else. Mirrors monolog-bundle's `excluded_http_codes` naming and behavior. Default `[]` exports everything. ([#68](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/68))
- **`traces.record_exception_min_status`** — skip the span `recordException()` event for `HttpExceptionInterface` exceptions whose status code is below the threshold (e.g. `500` drops the exception event for handled 404s, which never escape the SERVER span per the exception semconv). Non-HTTP exceptions are always recorded, and span status / `error.type` decisions are unchanged. Default `0` records every exception. ([#68](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/68))

## [3.2.0] - 2026-08-05

### Added

- **Recommended-tier semconv attributes** — `network.peer.address`/`network.peer.port` on HTTP SERVER spans (the immediate TCP peer, distinct from the proxy-resolved `client.address`), and `network.protocol.version` on HTTP server and client duration/body-size metrics (deliberately not on `http.server.active_requests`, which the spec's attribute table excludes).
- **End-to-end test harness (`e2e/`)** — boots a real kernel, exports over a real OTLP `http/json` pipeline to a real collector, and asserts on the spans the collector received; runs in CI (`.github/workflows/e2e.yml`). Catches the silent-export failure class that mocked tests cannot.
- **`docs/semantic-conventions.md`** — the conformance statement, deliberate deviations, and known limitations; the README was slimmed to standard bundle shape with details moved into `docs/`.
- **Gauge metric** — added support for gauge metrics in the MeterRegistry.

### Fixed

- **Handled 4xx responses no longer mark SERVER spans as errors** — semconv: "For HTTP status codes in the 4xx range span status MUST be left unset in case of SpanKind.SERVER". The error decision is now deferred from the exception event to response/finish time, so this also holds when a plain exception is mapped to 4xx via `#[WithHttpStatus]` or a custom exception listener (span Error status is irreversible in the SDK, so deciding early was unfixable after the fact). The exception event is always recorded; responses >= `error_status_threshold` keep the exception FQCN as `error.type`; unhandled exceptions (no response produced) mark the span Error with `error.type` at FINISH_REQUEST and now also record an `http.server.request.duration` sample with `error.type` (failed requests were previously invisible in the duration metric). **Dashboards note**: HTTP error-span counts will drop — those were false positives.
- **`http.response.status_code` is kept whenever one was received** — throwing accessors (`getContent(true)`/`getHeaders(true)`/`toArray(true)` on 4xx/5xx) and cancellations after headers arrived now record the received status on the client span and metrics (semconv: required "if and only if one was received").
- **Relative-URL requests keep Required client attributes on pre-transport failures** — the trace/metrics HTTP client decorators capture `base_uri` (from `withOptions()` or per-request options) and backfill `server.address`/`server.port` and an absolute, sanitized `url.full` when `request()` throws before an effective URL exists; query-only references resolve per RFC 3986 and scheme-relative (`//host`) URLs now get effective-URL enrichment so `url.full` ends up absolute. Known limit: `framework.http_client.scoped_clients` keep `base_uri` inside `ScopingHttpClient`, invisible to the decorators — those still rely on effective-URL enrichment.
- **`db.collection.name` omitted for multi-table SELECTs** — semconv conditions the attribute on the operation applying to a single collection; JOINs after the top-level FROM and inside derived tables no longer claim a single table (span names fall back to `{operation} {db.namespace}`).

## [3.1.0] - 2026-07-14

### Fixed

- **X-Ray tracer provider registers a shutdown flush** — with `traces.id_generator: xray`, the custom `TracerProvider` never registered a shutdown handler, so the default `BatchSpanProcessor` silently dropped most spans in short-lived PHP-FPM processes. `XRayBootstrapper` now registers `ShutdownHandler::register($provider->shutdown(...))` like the SDK autoloader does.
- **Failed requests first touched via `getStatusCode()` now record a failure metric** — `MeteredResponse::getStatusCode()` had no try/catch (unlike every other accessor), so a DNS/connect failure surfacing there left the request invisible in `http.client.request.duration`.
- **`toStream()` works with tracing and metrics both enabled** — the decorator stack is `TracedResponse` wrapping `MeteredResponse`, and `MeteredResponse` didn't implement `StreamableInterface`, so `TracedResponse::toStream()` always threw `LogicException` and flagged a successful request as an error. `MeteredResponse` now implements `StreamableInterface` and finalizes metrics at stream time.
- **Route-template warmer output is found on read-only-container deploys** — the warmer writes to `kernel.build_dir` but the resolver only searched `kernel.cache_dir`; on kernels separating the two, every process fell back to rebuilding the route collection at runtime. The resolver now checks both.
- **Messenger consumer `error.type` reflects the real handler exception** — `HandlerFailedException` wrappers (single-wrapped) are unwrapped via `getWrappedExceptions()` in `ErrorTypeResolver`, so error breakdowns no longer show a constant wrapper FQCN on consumer spans and metrics.
- **Messenger middleware survives app-defined bus middleware** — registration moved from `prepend()` to a compiler pass (`MessengerMiddlewarePass`): FrameworkBundle's `middleware` node uses `performNoDeepMerging()`, so any app configuring its own `middleware:` silently replaced the bundle's list and dropped tracing/metrics. The pass also inherits FrameworkBundle's own `default_bus` resolution, fixing single-custom-bus setups that previously aborted compilation ([#63](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/63) — thanks @d-mitrofanov-v).
- **`OpenTelemetryBundle::version()` no longer throws when not Composer-installed** — `InstalledVersions::getPrettyVersion()` throws `OutOfBoundsException` (rather than returning null) for unknown packages; the documented `"unknown"` fallback now actually applies (phar/single-file deploys).
- **Tag-aware pools keep `withSubNamespace()`** — Symfony 7.3+ `TagAwareAdapter` implements `NamespacedPoolInterface`, but the tag-aware decorator hid it, fataling on `withSubNamespace()`. Such pools now get the new `TraceableNamespacedTagAwareCachePool`.
- **SQL operation/target extraction hardened** — a comment between a CTE list and its body no longer wins keyword matching (`WITH x AS (...) /* delete old */ SELECT ...` reported `DELETE`), and `db.collection.name` for SELECTs now comes from the depth-zero `FROM`, so string literals (`SELECT 'from paris' ...`) and scalar subqueries in the select list can't hijack the table name. Doubled-quote escapes (`'it''s'`) are handled.
- **DBAL3 transaction methods return the driver result** — `beginTransaction()`/`commit()`/`rollBack()` on the traced DBAL3 connection discarded the inner result and always returned `true`.
- **DSN-style credentials and SigV2 signatures redacted** — `UrlSanitizer` now also redacts `AWSAccessKeyId`/`Signature` query params (SigV2 pre-signed URLs), handles protocol-relative URLs, and fully redacts userinfo containing a literal `@`.
- **HTTP server metrics drop `server.address`/`server.port`** — semconv marks them Opt-In on `http.server.request.duration`/`active_requests` because the Host header is client-controlled; keeping them allowed unbounded time-series cardinality from arbitrary Host headers.
- **`http.route` is never a raw concrete path** — when the route template can't be resolved and whole-segment substitution replaces nothing, the resolver now returns no route at all (per semconv) instead of emitting the request path as a metric dimension.
- **Long-running worker hygiene** — `OpenTelemetrySubscriber::reset()` now detaches scopes and ends spans for in-flight requests instead of dropping them (context-stack corruption on RoadRunner/FrankenPHP resets); `ConsoleSubscriber` no longer leaks a previous orphan span when commands without a `Command` instance run back-to-back; cached tracers no longer pin a pre-SDK-init noop tracer forever.
- **`OTEL_EXPORTER_OTLP_HEADERS`/`OTEL_RESOURCE_ATTRIBUTES` values are percent-encoded on merge** — values containing `,` or `=` no longer corrupt the whole variable; existing values are decoded before merging so the round-trip is lossless (the SDK/exporter url-decode on read per spec).
- **`traceway:doctor` correctness** — unknown `--only` names now error instead of running zero checks and exiting 0 in CI; non-numeric `--timeout` returns INVALID like other bad options; gRPC endpoints are probed with a TCP connect instead of an HTTP/1.1 HEAD that healthy collectors reject.
- **`composer test` no longer fails the SDK autoload test** — composer scripts export `COMPOSER_DEV_MODE`, which makes the SDK's `_autoload.php` a no-op; phpunit now clears it.
- **`Tracing::trace()` leaves span status UNSET on success** — per the OTel spec, instrumentation should not set `Ok`; error paths still set `ERROR`.
- **Trace/metrics parity** — the HTTP metrics subscriber honors `traces.error_status_threshold` (was hardcoded ≥ 500) and the trace subscriber validates `Content-Length` with the same `ctype_digit` guard as the metrics side. Cancelled HTTP client requests now record their span/duration with `error.type: cancelled` instead of vanishing.
- **`http.client.request.body.size` records with the final attribute set** — it was recorded pre-flight without `http.response.status_code`/`error.type`, so its dimensions never aligned with the duration histogram.
- **`server.address` for IPv6 hosts is emitted bare** (`::1`, not `[::1]`) across HTTP client spans and metrics.
- **`MeterRegistry` caches instruments by name + unit** — requesting a same-named instrument with a different unit no longer silently returns the first one.
- **`TraceContextProcessor` uses `SpanContext::isValid()`** instead of comparing against an all-zero trace id, so invalid-but-nonzero propagation input is not injected into logs.

### Changed

- **Config**: `excluded_paths` entries that are numeric scalars are now cast to path prefixes instead of silently dropped; `traces.enabled` info text documents master-switch behavior; using `%env()%` placeholders in `open_telemetry` config now fails with a clear explanation (the config is consumed at compile time) instead of a confusing type error.
- **Internal**: duplicated tracer/meter boilerplate, host-exclusion logic, transport-name extraction, short-class-name and default-port/IPv6 parsing consolidated into shared traits/helpers (`TracerAwareTrait`, `MeterAwareTrait`, `HostExclusionTrait`, `TraceableDbalTrait`/`MeteredDbalTrait`, `TransportNameResolver`, `ClassName`, `UrlParts`); the DBAL 3/4 middleware pairs are now thin signature shims and the cache decorators share one `traced()` span wrapper; dead code removed (`isConsoleAvailable()`, `DbMetricRecorder`'s unreachable `reset()`). The emitted `cache.pool` attribute is unchanged: CachePoolPass strips the tag's `name` before the bundle's pass runs, and the `name`-attribute fallback is kept (and now test-pinned) for custom pass orderings.

## [3.0.2] - 2026-07-07

### Fixed

- **Tag-aware cache pools stay tag-aware under the Symfony profiler** — `TraceableTagAwareCachePool` now implements `TagAwareAdapterInterface`, so Symfony's `CacheCollectorPass` wraps it in `TraceableTagAwareAdapter` rather than the plain `TraceableAdapter`. Injecting a decorated pool as a `TagAwareCacheInterface` previously failed with a type error in dev/profiler mode ([#59](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/59) — thanks @d-mitrofanov-v).
- **Messenger middleware respects a configured `default_bus`** — the tracing/metrics middleware is now prepended to the bus named by `framework.messenger.default_bus` (falling back to `messenger.bus.default`), instead of always targeting `messenger.bus.default`. Apps using a custom default bus no longer have to wire the middleware manually ([#60](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/60) — thanks @d-mitrofanov-v).
- **`traces.enabled` now acts as a master switch** — setting `traces.enabled: false` disables every trace subsystem (console, HTTP client, messenger, doctrine, cache, twig, scheduler, mailer) instead of only the request subscriber, so a single flag turns tracing off (e.g. in the test environment). Metrics and logs are unaffected ([#61](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/61) — thanks @d-mitrofanov-v).
- **Streamable traced responses cast to a real stream** — `TracedResponse` now implements `StreamableInterface`/`toStream()`, so Symfony's `TraceableResponse::toStream()` streams the underlying response instead of falling back to a lazy `StreamWrapper`; the span is finalized (or the error recorded) when the stream is produced ([#62](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/62) — thanks @d-mitrofanov-v).

## [3.0.1] - 2026-06-26

### Fixed

- **`cache:pool:prune` no longer fatals on a traced cache pool** — `TraceableCachePool` now implements `PruneableInterface` and delegates `prune()` to the inner pool. The prunable `cache.pool` tag transfers onto the decorator, so `CachePoolPrunerPass` selects it and the command called the missing `prune()` (`Call to undefined method ...::prune()`) on every scheduled run against a DB-backed pool. Mirrors Symfony's `TraceableAdapter` (returns `false` when the pool is not prunable); the `TraceableTagAwareCachePool`/`TraceableNamespacedCachePool` subclasses inherit it ([#57](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/57) — thanks @pflueg).
- **HTTP client spans/metrics finalize when a response is consumed via `stream()`** — a response read only through the streaming API previously left its span open until `__destruct()`/GC, producing wildly inflated durations in long-running workers. The stream now ends the span/metrics on the last chunk (and records the error on a transport-error chunk).
- **Decorators are now wired for `kernel.reset`** — the HTTP client (trace + metrics), cache pool, and mailer (`TraceableMailer`/`TraceableTransports`/`MeteredTransports`) decorators implement `ResetInterface` but were never tagged, so their cached tracer/`enabled` state never refreshed between work units in long-running workers (Swoole, RoadRunner, Messenger).
- **Doctrine span creation can no longer break a query** — `DbSpanBuilder` degrades to a non-recording span if the tracer throws (mirroring the metrics recorder), so a misconfigured SDK can no longer propagate an exception out of `query()`/`exec()`/prepared-statement execution. Tracing must never break the instrumented operation.
- **Empty `excluded_paths` entries are ignored** — an empty or whitespace-only string previously normalized to `/`, silently excluding all traffic from tracing/metrics. Such entries are now dropped (both `traces.excluded_paths` and `metrics.http_server.excluded_paths`).

## [3.0.0] - 2026-06-15

This is a **conformance major**: a full pass aligning every instrumentation with the current *stable* OpenTelemetry semantic conventions. There are no API changes for application code — the breaking changes are span-name, attribute-key, attribute-value, metric-bucket, and one config-validation change that mostly cause dashboards/alerts to regroup. See [UPGRADE-3.0.md](UPGRADE-3.0.md) for the full migration checklist. **Legacy flat config keys still work in 3.0** (removal deferred to 4.0 — see [UPGRADE-2.0.md](UPGRADE-2.0.md#timeline)).

### Fixed

- **`traces.doctrine.record_statements` now defaults to `false`** — per the database semconv, non-parameterized `query()`/`exec()` SQL should not be collected by default because it may carry unsanitized literals. SQL (`db.query.text`/`db.statement`) is no longer recorded unless you opt in. **Migration**: set `traces.doctrine.record_statements: true` to restore SQL on spans.
- **`url.full`/`url.query` redaction list updated to the current HTTP semconv** — the default sensitive-query-param deny-list is now `X-Amz-Signature`, `X-Amz-Credential`, `X-Amz-Security-Token`, `sig`, `X-Goog-Signature` (was the retired `AWSAccessKeyId`/`Signature` pair plus `sig`/`X-Goog-Signature`). Closes a gap where AWS presigned-URL signatures and credentials leaked into client-span `url.full`.
- **`QUERY` added to the default known-HTTP-methods list** (httpbis safe-method-with-body draft, present in the vendored sem-conv) so `QUERY` requests are no longer normalized to `_OTHER`.
- **Mailer transport span omits an empty `messaging.message.id`** instead of emitting a blank attribute when `SentMessage::getMessageId()` returns `''`.
- **HTTP client spans/metrics backfill transport-level attributes at finalize** — `network.peer.address`/`network.peer.port` (from `primary_ip`/`primary_port`), `network.protocol.version` (curl version constant mapped to `1.1`/`2`/`3`), and — closing the last Required-attribute gap — relative `base_uri` requests now resolve `server.address`/`server.port` and an absolute, sanitized `url.full` from the effective URL.
- **Messenger spans carry `messaging.message.id`** from `TransportMessageIdStamp` on both producer and consumer sides.
- **`error_status_threshold` minimum raised from 400 to 500** — OTel forbids `Error` status for 4xx responses on server spans; the config can no longer express a spec violation. **Migration**: configs using 400–499 fail validation at boot.
- **`url.full` removed from server spans** — it is a client-span attribute per semconv; servers carry `url.path`/`url.query`/`url.scheme`. **Migration**: query `url.path` instead.
- **Route templates resolve from a warmed cache, not the router** — new `RouteTemplateCacheWarmer` dumps a route-name → path-template map at `cache:warmup`; `RouteTemplateResolver` reads it (opcache-shared, free at runtime) and only falls back to `Router::getRouteCollection()` when no warmed cache exists. Calling `getRouteCollection()` per request would rebuild the full route collection under PHP-FPM — a measurable regression in the first iteration of this change, caught before release.
- **Console spans carry the cli-semconv Required attributes** — `process.pid` and `process.executable.name` were missing entirely; `process.command_args` is now the real process argv as a string array (was a single reconstructed string). Also: nested re-runs of the same Command instance no longer leak the previous span/scope.
- **Twig extension is now actually wired for `kernel.reset`** — the DI definition lacked `setAutoconfigured(true)`, so `reset()` was never invoked by `services_resetter`: a throwing top-level template leaked its span with a permanently-active scope (context-stack corruption) for the life of the worker. Drained orphans now end with status Unset (only exception-proven nested orphans are marked Error).
- **`MeteredResponse::__destruct` no longer blocks on the network** — it previously forced the lazy response to complete (up to the full request timeout) when garbage-collecting an unconsumed response; it now reads the non-blocking `http_code` info and skips never-started responses.
- **Scheduler recurring-message overwrite guard** — `RecurringMessage` reuses the same message instance per trigger; a missed PostRun no longer leaks the prior span/scope on the next run.
- **Messenger producer destination only set when unambiguous** — multi-transport routing previously recorded just the last `SentStamp`'s transport; per semconv the attribute is now set only when a single destination applies.
- **`OtelLogHandler` skips the `trace_flags` extra key** — avoids duplicating the LogRecord's native trace context as a flat attribute.
- **Twig spans are now exception-safe** — Twig's profiler hooks skip `leave()` when a template throws, leaving the span open with a leaked scope, a wrong duration (closed only at `reset()`/destruct), and out-of-order scope detaching. `leave()` now closes any nested orphans (in reverse order, preserving scope nesting) and marks them `Error` with "Template rendering did not complete"; `reset()`/destruct drains do the same.
- **Cache spans set `error.type` on failure** (exception FQCN via `ErrorTypeResolver`), matching every other instrumentation in the bundle; `cache.tags` is now a native string-array attribute instead of a comma-joined string.
- **Scheduler spans leave status `Unset` on success** (and on ignored failures) instead of forcing `Ok` — per OTel trace API guidance, `Ok` is reserved for explicit app-level marking. Ignored failures still record the exception event and `error.type`.
- **Monolog `TraceContextProcessor` now also injects `trace_flags`** (W3C two-hex form, e.g. `01`) alongside `trace_id`/`span_id`, so non-OTel log sinks can tell sampled from unsampled traces when joining logs to traces.
- **Messenger and Mailer instrumentation conform to the current OTel messaging semconv (breaking span-name and operation-type changes)** — six fixes:
  - *`messaging.operation.type: publish` → `send`*: `publish` was renamed in the messaging conventions (the vendored sem-conv marks it `@deprecated Replaced by 'send'`).
  - *Required `messaging.operation.name` now set* on messenger producer (`send`) and consumer (`process`) spans — previously only the metrics middleware and Scheduler satisfied this.
  - *Span names use semconv operation-first ordering*: `send {ShortMessageClass}` / `process {ShortMessageClass}` (was `{ShortMessageClass} publish/process`). The message class is kept as the low-cardinality target — deliberately not the spec's `{destination}` — so task backends (Traceway) keep grouping Tasks per message type instead of collapsing to one group per transport. **Migration**: Traceway Task groups rename once (e.g. `SendWelcomeEmail process` → `process SendWelcomeEmail`).
  - *Producer spans now carry `messaging.destination.name`* (conditionally required) resolved from the `SentStamp` after dispatch; *`error.type`* now set on both messenger failure paths via `ErrorTypeResolver`.
  - *`root_spans: true` no longer loses producer correlation*: the consumer root span now carries a span link to the dispatching trace context (the spec's default correlation mechanism) instead of dropping it.
  - *`messaging.client.sent.messages` no longer counts sync-handled messages*: dispatches that produce no `SentStamp` never reached a broker (spec: "MUST NOT count messages that were created but haven't yet been sent"); failed dispatches still record `messaging.client.operation.duration` with `error.type`. **Migration**: apps with sync-handled buses will see this counter drop — that traffic was never broker traffic.
  - *Mailer*: the bus-level span is now `create {transport}` with `messaging.operation.type/name: create` (PRODUCER, per the spec's operation table) so it no longer duplicates the transport-level `send {transport}` CLIENT span's identity; `email.message_id` renamed to the standard `messaging.message.id`; success spans leave status Unset instead of forcing `Ok` (also applied to messenger spans), per the trace API guidance that `Ok` is reserved for explicit user marking.
- **Doctrine instrumentation conforms to the stable OTel database semconv (breaking `db.system.name` value changes for MSSQL/Oracle/unknown drivers)** — five fixes:
  - *`db.system.name` carries real enum values*: `microsoft.sql_server` (was `mssql`), `oracle.db` (was `oracle`), new `ibm.db2`, and unknown drivers now fall back to `other_sql` instead of leaking the raw Doctrine driver string. MariaDB is detected via the connection's `serverVersion` param (e.g. `10.11.2-MariaDB` → `mariadb`). The dual-emitted deprecated `db.system` attribute keeps its legacy values (`mssql`, `oracle`, `db2`) via the new shared `DbSystemResolver` (also de-duplicates resolution between the trace and metric drivers). **Migration**: dashboards filtering `db.system.name` on `mssql`/`oracle` must switch to the new values.
  - *`db.response.status_code`* (conditionally required on failure): SQLSTATE from Doctrine's `Driver\Exception::getSQLState()` is now recorded on failed spans and metric points.
  - *DB-specific histogram buckets*: `db.client.operation.duration` now uses the database semconv advisory `[0.001 … 10]` (new `DurationBoundaries::DB_SECONDS`) instead of the HTTP boundaries — sub-millisecond queries no longer collapse into the ≤5ms bucket. **Migration**: bucket layout of this metric changes.
  - *SQL operation extraction hardened*: leading comments (`/* */`, `--`, `#`), wrapping parentheses, and CTEs (`WITH … SELECT`) now resolve to the real statement verb instead of garbage tokens like `/*`, `(SELECT`, or `WITH`; unparseable SQL falls back to target → namespace → `db.system.name` for the span name (per spec) instead of the invented `UNKNOWN` token, and no longer emits `db.operation.name`.
  - *Span-side `error.type` now uses `ErrorTypeResolver`* (anonymous exception classes resolve to their parent FQCN), matching the metric side; failure handling is centralized in `DbSpanBuilder::recordFailure()`. `db.query.summary` is now also emitted on the duration metric (recommended attribute).
- **HTTP spans and metrics conform to the stable OTel HTTP semconv (breaking span-name and `http.route` changes)** — six fixes across server and client instrumentation:
  - *Method normalization*: unknown HTTP methods are normalized to `_OTHER` with the raw value preserved in `http.request.method_original` (spec MUST). The known-method list is RFC 9110 + PATCH, overridable via `OTEL_INSTRUMENTATION_HTTP_KNOWN_METHODS`.
  - *Span names*: server spans start as bare `GET` (previously `HTTP GET`) and become `GET /api/items/{id}` after routing; client spans are named by bare method (previously `GET api.example.com`), both per the spec's `{method} {target}` rules. Unknown methods use `HTTP`.
  - *`http.route` comes from the real route template*: resolved from the router's route collection via the new `RouteTemplateResolver` (cached per route name), with whole-segment parameter substitution as fallback — the old substring `str_replace` could corrupt static segments (param value `a` mangling `/api`). Unrouted requests no longer leak the raw URL path into `http.route` or the span name (spec MUST NOT). **Migration**: endpoints whose synthesized template differed from the real route path (e.g. routes with `.{_format}` suffixes) will regroup once under the new string.
  - *`error.type`* (spec conditionally required) now set everywhere it was missing: server spans (exception FQCN, or status code string for >= threshold responses), client spans (status string for >= 400, exception FQCN for transport errors), server metrics (5xx without exception), client metrics (>= 400 responses).
  - *Client `server.address`/`server.port`*: default ports are inferred from the scheme (443/80) so the spec-required `server.port` is present on default-port URLs; relative/unparseable URLs omit `server.address` instead of recording the literal `unknown`.
  - *URL redaction* (spec MUST NOT carry credentials): `url.full` redacts `user:pass@` to `REDACTED:REDACTED@`, and the semconv-listed sensitive query params (`AWSAccessKeyId`, `Signature`, `sig`, `X-Goog-Signature`) are redacted in `url.full` and `url.query`.
  - Also: `network.protocol.version` reports `2`/`3` instead of `2.0`/`3.0`, and `TracedResponse::getStatusCode()` now records transport errors on the span instead of silently ending it in the destructor.
- **Console command spans now conform to OTel CLI semconv and classify as Tasks (breaking attribute changes)** — `ConsoleSubscriber` emitted the command root span as `SERVER` with a `process.command` attribute. Task-oriented backends (Traceway) classify a span as a Task only when it is `CONSUMER` or a root `INTERNAL` span carrying `console.command`, so every `bin/console` run was silently dropped and its child spans orphaned. The span kind is now `INTERNAL` (the [CLI span spec](https://opentelemetry.io/docs/specs/semconv/cli/cli-spans/) says the callee span "SHOULD be INTERNAL"; no other PHP console instrumentation uses `SERVER`) and the command name is recorded as `console.command`, matching keepsuit's Laravel instrumentation. Attributes renamed to their real semconv keys: `process.exit_code` → `process.exit.code`, `process.command.args` → `process.command_args` (neither old name exists in the semconv registry). Failed commands now also carry `error.type` (exception FQCN via `ErrorTypeResolver`, or the exit code as a string when no exception was recorded), conditionally required by the CLI spec. **Migration**: dashboards or alerts querying `process.command`, `process.exit_code`, or `process.command.args` must switch to the new keys.

## [2.2.1] - 2026-06-11

### Fixed

- **Cache pools declared via `ChildDefinition` now classify correctly** — the default shape of `framework.cache.pools` pools (a `ChildDefinition` of `cache.adapter.filesystem` / `cache.adapter.redis` / etc. with no class set on the child) was falling through to plain `TraceableCachePool`. On Symfony 7.3+ this crashed container compilation via `CheckAliasValidityPass` because `NamespacedPoolInterface` is aliased to `cache.app`. `CacheTracingPass` now walks the parent chain to resolve the effective class before classifying ([#55](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/55) — thanks @d-mitrofanov-v).

### Docs

- **`grpc` protocol prerequisites documented** — README now flags that `protocol: grpc` requires the `ext-grpc` PHP extension and the `open-telemetry/transport-grpc` Composer package ([#54](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/54)).

## [2.2.0] - 2026-06-01

### Added

- **`traceway:doctor` diagnostic command** — new `traceway:doctor` (alias `debug:traceway`) runs a suite of checks across runtime extensions (`ext-opentelemetry`, `ext-protobuf`), SDK configuration (service name, OTLP endpoint, protocol, traces exporter, sampler, tracer provider), bundle wiring (Messenger middleware registration, OtelLogHandler registration, X-Ray dependency presence), and OTLP endpoint reachability. Supports `--format=json` with a stable envelope (`{version, summary, checks}`) for CI consumption; `--skip-network` skips connectivity checks; `--only=<names>` filters to a comma-separated subset; `--fail-on=info|warning|error` controls the exit-code threshold (default `error`); `--timeout=<seconds>` bounds network checks. Severities are `info`, `warning`, `error` ([#53](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/53)).
- **SDK configuration via bundle config** — new `open_telemetry.sdk.*` section lets you set OpenTelemetry SDK env variables through Symfony's configuration system rather than the shell or Composer-time env. `sdk.autoload_enabled: true` toggles `OTEL_PHP_AUTOLOAD_ENABLED` from bundle config and re-executes the SDK's `_autoload.php` — solving the case where Symfony's Dotenv runs too late for autoload to see it (so `.env.local` and Symfony Secrets now work for the autoload toggle). `sdk.resource_attributes` and `sdk.exporter_otlp_headers` accept key/value maps that merge into `OTEL_RESOURCE_ATTRIBUTES` and `OTEL_EXPORTER_OTLP_HEADERS` respectively, with bundle values winning over any pre-existing env entries — primarily intended for Symfony Secrets interpolation (e.g. `'Authorization': 'Bearer %env(OTEL_API_BEARER_TOKEN)%'`). `sdk.use_putenv` (off by default for thread-safety) opts into mirroring writes via `putenv()` alongside `$_SERVER`/`$_ENV`. The whole section is `canBeEnabled()`-style: setting any sub-key implicitly enables it; set `sdk.enabled: false` to suppress ([#49](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/49) — thanks @AndreasA).

## [2.1.0] - 2026-05-29

### Added

- **Native AWS X-Ray support** — new `traces.propagator` config key (`w3c` default, `xray`, `w3c+xray`) swaps the global `TextMapPropagator` for AWS X-Ray's `X-Amzn-Trace-Id` header format; all context injection and extraction across HTTP, HttpClient, and Messenger updates automatically. New `traces.id_generator` config key (`default`, `xray`) builds a `TracerProvider` using the SDK's env-var auto-configuration factories plus `XRayIdGenerator`, producing epoch-prefixed trace IDs that X-Ray's UI renders as request timestamps. Both options require `open-telemetry/contrib-aws` (added to `suggest`); a clear `LogicException` is thrown at container boot if the package is absent. The `w3c+xray` propagator mode writes both `traceparent` and `X-Amzn-Trace-Id` simultaneously via `MultiTextMapPropagator`, useful during a gradual migration ([#46](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/46) — thanks @FrameAutomata).

### Fixed

- **PHP 8.5 deprecations** — replaced `SplObjectStorage::contains()` / `detach()` (deprecated in 8.5) with `offsetExists()` / `offsetUnset()` in the Console, Scheduler, and Twig instrumentation ([#48](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/48) — thanks @MrYamous). Removed `ReflectionProperty::setAccessible()` / `ReflectionMethod::setAccessible()` calls from the test suite (no-op since PHP 8.1, deprecated in 8.5).

## [2.0.0] - 2026-05-15

### Changed (breaking)

- **Config restructured to nested, signal-grouped shape** — every top-level flat key migrates under `traces:`, `metrics:` (unchanged), or `logs:`. Aligns with the OpenTelemetry specification, the `OTEL_*` env-var convention, and the existing nested `metrics:` node we've shipped since v1.7.0. Existing v1.x flat config **keeps working** with a deprecation per key; flat keys are scheduled for removal in v3.0. Setting both a legacy flat key and its nested equivalent in the same configuration block throws `InvalidConfigurationException`. See [UPGRADE-2.0.md](UPGRADE-2.0.md) for the complete flat→nested mapping.
- **`log_export_unprefixed_attributes` default flipped from `false` to `true`** — Monolog `context` and `extra` fields are now emitted as flat OTel attributes by default, matching the cross-ecosystem norm (Java logback, Python `LoggingHandler`, .NET `OpenTelemetryLogger`, JS Winston). The new path is `logs.export.unprefixed_attributes`. If your dashboards depend on the v1.x `monolog.context.*` / `monolog.extra.*` prefixed shape, set it explicitly to `false`. The knob has existed since v1.8.0 ([#39](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/39)) so users have had a release cycle to migrate before the default change.

### Deprecated

- **All v1.x flat config keys** — every key triggers a Symfony deprecation pointing at its new nested location. Removal scheduled for v3.0. Run `bin/console cache:clear` after upgrading to surface the deprecations in the dev log. Full mapping in [UPGRADE-2.0.md](UPGRADE-2.0.md).

### Added

- **`logs:` configuration node** — groups Monolog correlation (`logs.correlation.enabled`, formerly `monolog_enabled`) and native OTel log export (`logs.export.*`, formerly `log_export_*`) under one signal-aligned section.
- **Instrumentation scope version + schema URL** — every `Tracer`, `Meter`, and `Logger` the bundle obtains from the OTel SDK now reports the full `(name, version, schemaUrl)` tuple required by the OTel instrumentation-scope spec (a SHOULD-level recommendation we previously missed). Version is resolved at runtime via Composer's `InstalledVersions::getPrettyVersion()` so it always reflects the actual installed release. Schema URL is pinned to `https://opentelemetry.io/schemas/1.32.0` (the version of `open-telemetry/sem-conv` we target). Backends like Tempo, Datadog, and Honeycomb can now filter by `otel.scope.version` to slice telemetry per bundle release.

## [1.9.0] - 2026-05-15

### Added

- **Mailer tracing** — new `TraceableMailer` decorator emits a PRODUCER span around `MailerInterface::send()`, and new `TraceableTransports` decorator emits a CLIENT span around the transport-level send. Attribute shape follows OTel messaging semconv (`messaging.system=symfony_mailer`, operation name/type, destination from `X-Transport` header, `error.type` on failure) plus ECS-aligned email keys (`email.to.count`, `email.message_id`, opt-in `email.subject`) anticipating [semantic-conventions#927](https://github.com/open-telemetry/semantic-conventions/issues/927). Auto-activates when `symfony/mailer` is installed; opt out with `mailer_enabled: false`. Subject capture is opt-in via `mailer_record_subject: true` (PII-adjacent). When `framework.mailer.message_bus` is set, the PRODUCER span correctly scopes to the dispatch only; the CLIENT span later covers the worker-side transport send ([#40](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/40)).
- **Symfony Scheduler instrumentation** — new `SchedulerSubscriber` emits a CONSUMER span per scheduled task run with OTel messaging semconv attributes plus a Traceway-specific `scheduler.*` namespace for trigger metadata. Pre/Post/Failure events drive span lifecycle; cancellations via `PreRunEvent::shouldCancel(true)` are recorded as `scheduler.cancelled` so they remain observable. Because scheduler dispatches flow through the Messenger bus, `OpenTelemetryMiddleware` auto-suppresses its own PRODUCER/CONSUMER spans on envelopes carrying Symfony's `ScheduledStamp` — letting the richer scheduler span own the work unit without duplicate spans. Auto-activates when `symfony/scheduler` is installed; opt out with `scheduler_enabled: false` ([#41](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/41)).
- **Incoming HTTP server metrics** — new `OpenTelemetryMetricsSubscriber` emits `http.server.request.duration` (Histogram, semconv Stable), `http.server.active_requests` (UpDownCounter), `http.server.request.body.size`, and `http.server.response.body.size` (Histograms) with OTel HTTP server semconv attributes. Only main requests are measured (sub-requests are already covered by the main duration); metric recording failures never mask request handling. Off by default; enable with `metrics.http_server.enabled: true`. `metrics.http_server.excluded_paths` lets you skip routes like `/health` and `/_profiler` ([#30](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/30) — thanks @srekcud).
- **Mailer transport metrics** — new `MeteredTransports` decorator emits `messaging.client.operation.duration` (Histogram, `s`) and `messaging.client.sent.messages` (Counter, `{message}`) on outbound transport sends, with OTel messaging attributes (`messaging.system=symfony_mailer`, operation name/type, destination from `X-Transport` header, `error.type` on failure). Off by default; enable with `metrics.mailer.enabled: true`. Decoration priority places it inside the existing `TraceableTransports` so metric data points record within the active trace span scope, enabling SDK-level exemplar linkage from metric points back to traces.

### Changed

- **Internal: shared `DurationBoundaries::SECONDS` constant** — bucket boundaries for every second-based duration histogram in the bundle are now centralized in `Traceway\OpenTelemetryBundle\Metrics\DurationBoundaries`. The previously public-but-undocumented per-class `DURATION_BUCKET_BOUNDARIES` constants on `MeteredHttpClient`, `OpenTelemetryMetricsMiddleware`, `OpenTelemetryMetricsSubscriber`, `DbMetricRecorder`, and `MeteredTransports` have been removed. If you reference any of them in your own code, switch to `DurationBoundaries::SECONDS`.

### Fixed

- **`HttpClientMetricsPass` decoration-priority comment** — was incorrect about Symfony's priority direction (claimed `MeteredHttpClient` wraps `TraceableHttpClient`; the actual decoration ordering is the inverse, with metrics recorded inside the active trace span scope). No behavior change — runtime ordering was already correct for exemplar linkage; only the explanatory comment was misleading future readers.
- **`OpenTelemetryTestKernel` cache directory collision under PHPUnit 13** — the test kernel keyed its cache directory on `spl_object_id($this)`, which PHP recycles after garbage collection. Under PHPUnit 13's earlier teardown lifecycle, a second test could be assigned the same object ID as a destroyed first kernel and silently load the previous test's compiled container — masking its own config and producing flaky failures in `BundleBootTest`. Now uses `getmypid() . '_' . $counter` where the counter is a monotonic per-process value, so the cache dir is unique both within a process (no ID recycling) and across concurrent PHP processes (paratest, accidental parallel `phpunit` invocations).

### Maintenance

- **PHPUnit 13 compatibility** — every `@dataProvider` and `@group` docblock annotation across `tests/Doctrine/Middleware/` was migrated to the PHP 8 attribute equivalents (`#[DataProvider]`, `#[Group]`). PHPUnit 13 removed support for docblock metadata; under it, unmigrated `@dataProvider` annotations silently fall through to argument-less invocation and throw `ArgumentCountError`. `phpunit/phpunit` require-dev constraint expanded to `^10.0 || ^11.0 || ^13.0` so the existing CI matrix (PHP 8.1 through 8.4) picks the highest compatible version on each row: PHP 8.1 → PHPUnit 10, PHP 8.2 → PHPUnit 11, PHP 8.4 → PHPUnit 13. PHPUnit 12 is omitted (short-lived release between Feb–Sep 2025, immediately superseded by 13 with overlapping PHP version support, so testing it adds matrix complexity for no coverage gain).

## [1.8.0] - 2026-05-11

### Added

- **OTel `code.*` log attributes (semconv Stable)** — `OtelLogHandler` now emits `code.file.path`, `code.line.number`, and `code.function.name` on log records, promoted from Monolog's `IntrospectionProcessor` extras. Backends with source-link support (Jaeger, Tempo, Datadog, etc.) render these as clickable links to your log call sites ([#36](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/36))
- **`log_export_capture_code_attributes` config flag** — opt-in `debug_backtrace` fallback to resolve the new `code.*` attributes when `Monolog\Processor\IntrospectionProcessor` is not installed. Off by default; prefer installing the processor for zero-overhead resolution ([#36](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/36))
- **`log_export_unprefixed_attributes` config flag** — opt into the flat cross-ecosystem attribute shape (Java/Python/.NET/JS all emit user log fields flat). When `true`, `$record->context` and `$record->extra` keys are emitted unprefixed instead of under `monolog.context.*` / `monolog.extra.*`. Default `false` for backward compatibility; will flip to `true` in v2.0 ([#39](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/39))
- **Outgoing HTTP client metrics** — new `MeteredHttpClient` decorator emits `http.client.request.duration` (Histogram, semconv Stable), `http.client.request.body.size`, and `http.client.response.body.size` (Development) with OTel HTTP semantic-convention attributes. Off by default; enable with `metrics.http_client.enabled: true` ([#29](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/29) — thanks @srekcud)
- **Doctrine DBAL metrics** — new metered middleware emits `db.client.operation.duration` (Histogram) for every DBAL query, exec, prepared statement execution, and transaction control. Off by default; enable with `metrics.doctrine.enabled: true` ([#31](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/31) — thanks @srekcud)
- **`Tracing` implements `ResetInterface`** — the manual-instrumentation helper now joins every other lazy-tracer class in the bundle, clearing its cached tracer state between Symfony `kernel.reset` cycles. Closes the last `ResetInterface` gap; matters in long-running processes (Messenger workers, FrankenPHP, RoadRunner, Swoole) ([#38](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/38))

### Changed

- **`monolog.channel` attribute no longer emitted on log records** — the Monolog channel is exclusively represented as the OTel `InstrumentationScope` name (matching Java logback, Python `LoggingHandler`, .NET `OpenTelemetryLogger`, and JS Winston, none of which duplicate the channel/logger name as an attribute). If your dashboards filter by `monolog.channel = "X"`, switch to filtering by the scope name instead ([#37](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/37))
- **`monolog.extra.{file,line,class,callType,function}` no longer emitted when `IntrospectionProcessor` extras are present** — those keys are promoted to canonical `code.*` attributes (see Added). Users running without `IntrospectionProcessor` are unaffected; users running with it should migrate dashboard queries to the new `code.*` keys ([#36](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/36), [#37](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/37))

### Fixed

- **`TraceableHttpClient::request()` cleanup-ordering bug** — if `$span->recordException()` or `$span->setStatus()` itself threw inside the catch block (rare, but possible when the OTel SDK or attribute serializer fails), `$inFlight` was left `true` and the scope was not detached, silently suppressing all future HTTP client spans on that instance until `reset()` fired. Cleanup is now wrapped in a `try { try { ... } catch (...) { record; end; throw; } } finally { detach; inFlight=false; }` shape that matches `Tracing::trace()`. Most users won't have observed the symptom, but the failure mode would have been particularly bad in long-running Messenger workers ([#38](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/38))

## [1.7.0] - 2026-05-10

### Added

- **Metrics foundation** — new `MeterRegistry` service and `OpenTelemetryMetricsMiddleware` for Symfony Messenger consumer-side metrics (`messaging.process.duration` histogram, `messaging.client.consumed.messages` counter) with OTel semantic convention attributes. Off by default; enable with `metrics.enabled: true` and `metrics.messenger.enabled: true` ([#27](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/27))
- **`Util\ErrorTypeResolver`** — shared utility for resolving `error.type` attribute from exceptions, with anonymous class fallback to parent FQCN ([#32](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/32))
- Unit and functional test coverage improvements ([#20](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/20))

### Fixed

- **`TraceableHttpClient::stream()` breaks `RetryableHttpClient`** — stream chunks were keyed by the inner (unwrapped) response instead of the `TracedResponse` wrapper, causing `UnexpectedValueException: Object not found` in `AsyncResponse` when any decorator using `AsyncResponse` (e.g. `RetryableHttpClient`) sat above `TraceableHttpClient` in the chain. Now re-keys chunks using `SplObjectStorage`, mirroring Symfony's own `TraceableResponse::stream()` pattern ([#34](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues/34), [#35](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/35))
- **Metrics never mask handler exceptions** — metric recording failures are swallowed so a broken meter provider cannot interfere with Messenger message handling ([#27](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/27))
- **Second-based histogram buckets** — `messaging.process.duration` now uses explicit second-based bucket boundaries aligned with OTel conventions ([#27](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/27))
- **Anonymous class `error.type`** — classes containing `@anonymous` in their FQCN now fall back to the parent class name ([#27](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/27))
- **PHP 8.1 compat** — replaced `iterator_to_array()` with spread operator where needed ([#27](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/27))

## [1.6.1] - 2026-04-16

### Fixed

- **Bundle loading order crash with `log_export_enabled: true`** — `OtelLogHandler` and `OtelLoggerFlushSubscriber` service definitions are now registered in `prepend()` instead of `load()`, so they exist before `MonologBundle::load()` compiles its handler references regardless of bundle registration order in `bundles.php` ([#17](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues/17), [#18](https://github.com/tracewayapp/opentelemetry-symfony-bundle/pull/18) — thanks @srekcud)

## [1.6.0] - 2026-04-13

### Added

- **Monolog log export via OpenTelemetry Logs API** — new `OtelLogHandler` bridges Monolog records into the OTel Logs API with native trace correlation, per-channel instrumentation scopes, microsecond timestamp precision, and exception attributes. Off by default; enable with `log_export_enabled: true` (also requires `symfony/monolog-bundle`)
- **`log_export_enabled` / `log_export_level` config keys** — opt-in toggle and minimum severity filter for the new OTel log export pipeline
- **`OtelLoggerFlushSubscriber`** — flushes the `LoggerProvider` on `kernel.terminate` and `console.terminate` so log records queued in `BatchLogRecordProcessor` are not lost when a request finishes faster than the batch processor's scheduled flush interval
- **Re-entrance guard in `OtelLogHandler`** — prevents infinite loops when the OTel exporter itself emits a log record (e.g. an instrumented HTTP client logging a failed OTLP send), matching `TraceableHttpClient`'s `$inFlight` pattern
- **Loud failure when `log_export_enabled: true` but `symfony/monolog-bundle` is missing** — `OpenTelemetryExtension::prepend()` now throws `LogicException` with a clear install hint instead of silently no-op'ing (the previous behavior masked the misconfiguration because `prependExtensionConfig` stores config for nonexistent extensions without error)

## [1.5.0] - 2026-04-10

### Added

- **Doctrine DBAL 3 tracing support** — version-specific classes (`TraceableConnectionDbal3`/`Dbal4`, `TraceableStatementDbal3`/`Dbal4`) with runtime detection via `VersionAwarePlatformDriver` interface existence; DBAL 3 users now get full query tracing instead of auto-disabled Doctrine instrumentation ([#8](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues/8))
- **`NamespacedPoolInterface` support** — `CacheTracingPass` now selects `TraceableNamespacedCachePool` for cache pools implementing `NamespacedPoolInterface` (Symfony 7.3+), fixing container compilation failures; guarded with `interface_exists()` so Symfony < 7.3 is unaffected ([#11](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues/11))

### Fixed

- **ConsoleSubscriber orphaned spans** — `ConsoleSubscriber::reset()` now properly detaches active spans before clearing storage, preventing orphaned spans in long-lived workers (Messenger, Swoole, RoadRunner) ([#9](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues/9))

## [1.4.4] - 2026-04-04

### Fixed

- **Doctrine config default not normalized** — `doctrine_enabled` default value now uses a shared `$isDbalCompatible` closure so it evaluates correctly even when no config is set manually, following FrameworkBundle's `$enableIfStandalone` pattern ([#8](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues/8))

## [1.4.3] - 2026-04-04

### Changed

- **Doctrine DBAL 3 graceful degradation** — removed the `doctrine/dbal: <4.0` conflict rule from `composer.json` so the bundle can be installed alongside DBAL 3; Doctrine tracing is now auto-disabled via Symfony config normalization when DBAL < 4.0 is detected, keeping all other instrumentations (HTTP, Console, Messenger, Cache, Twig, Monolog) fully functional ([#8](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues/8))

## [1.4.2] - 2026-04-03

### Added

- `doctrine/dbal: <4.0` conflict rule in `composer.json` — Composer now blocks installation with DBAL 3 instead of failing at runtime with TypeErrors
- Doctrine DBAL 3 support added to roadmap

## [1.4.1] - 2026-04-03

### Changed

- **Service version via environment** — `service.version` is no longer set automatically from the bundle; configure it via `OTEL_RESOURCE_ATTRIBUTES=service.version=1.0` for per-deployment control
- Removed `OpenTelemetryBundle::VERSION` constant (no longer used)
- Added Releases section to `CONTRIBUTING.md`
- Updated `CLAUDE.md` release instructions to reflect manual tagging process

## [1.4.0] - 2026-04-02

### Fixed

- **Infinite recursion in UrlGenerator** — OTel span/scope objects are now stored in a `WeakMap` instead of `$request->attributes`, preventing them from leaking into Symfony's `UrlGenerator::doGenerate()` where `array_walk_recursive` caused stack overflow on redirects (e.g. login, access denied)
- **Cache pool type errors in debug mode** — `TraceableCachePool` constructor no longer requires the inner pool to implement `CacheInterface` and `AdapterInterface` upfront; checks are deferred to methods that need them, fixing `TypeError` when Symfony wraps pools with `TraceableAdapter` in dev mode

### Added

- `DEPLOYMENT.md` — step-by-step deployment guide covering PHP extensions, FPM environment configuration, bundle setup, verification, and troubleshooting

## [1.3.3] - 2026-04-01

### Fixed

- **Memory leaks in long-running processes** — `ConsoleSubscriber`, `OpenTelemetrySubscriber`, `TraceableCachePool`, and `OpenTelemetryMiddleware` now implement `ResetInterface`, allowing Symfony's `services_resetter` to clear cached tracer/enabled state between requests in Messenger workers, Swoole, RoadRunner, and FrankenPHP
- **Orphaned console spans** — `ConsoleSubscriber` now uses `SplObjectStorage` for per-command span storage instead of single instance properties, preventing span overwrites when a command crashes before `onTerminate`
- **Twig `spl_object_id` reuse** — `OpenTelemetryTwigExtension` now uses `SplObjectStorage` instead of `spl_object_id()` keyed arrays, eliminating the theoretical risk of matching a wrong span after garbage collection

## [1.3.1] - 2026-03-12

### Added

- `http_client_excluded_hosts` configuration option — exclude specific hostnames from outgoing HTTP client tracing (e.g. your OTLP collector)
- OTLP endpoint auto-exclusion — `TraceableHttpClient` automatically skips tracing for calls matching `OTEL_EXPORTER_OTLP_ENDPOINT`, preventing instrumentation loops
- Re-entrance guard in `TraceableHttpClient` — nested HTTP calls made while a traced call is in-flight (e.g. exporter, security token validation) are passed through without creating duplicate spans
- 256 unit tests with 649 assertions (up from 250/640)

### Fixed

- **HttpClient instrumentation loop** — when `traces_enabled` and `http_client_enabled` were both active, outgoing HTTP calls from Symfony internals (security, OTLP export) could create unbounded spans leading to memory exhaustion
- **Cache `AdapterInterface` compatibility** — `TraceableCachePool` now implements `Symfony\Component\Cache\Adapter\AdapterInterface`, fixing `TypeError` with Symfony's `TraceableAdapter` (web profiler) in dev mode
- **Console scope detach notice** — `ConsoleSubscriber` now suppresses `DebugScope` notices during `__destruct` cleanup (fires when `onTerminate` never runs due to fatal error or `exit()`) and detaches scope before ending span (correct OTel ordering)
- **Memory cleanup in `OpenTelemetrySubscriber`** — span, scope, and exception references are removed from the Request attributes bag in `onFinishRequestEndSpan` and `onTerminate`, preventing accumulation in long-running processes or functional tests
- **Request body size optimization** — `onResponse` now uses the `Content-Length` header for request body size instead of reading the full body via `getContent()`, avoiding unnecessary memory allocation for large payloads
- **Doctrine DBAL 3 conflict** — added `conflict: doctrine/dbal: "<4.0"` to `composer.json` since DBAL 3's method signatures (`execute($params)`, `beginTransaction(): bool`) are incompatible with DBAL 4's abstract middleware classes; DBAL 3 is EOL

## [1.3.0] - 2026-03-12

### Added

- **Monolog log-trace correlation** — `TraceContextProcessor` automatically injects `trace_id` and `span_id` into every Monolog log record's `extra` array, enabling one-click navigation from logs to traces in your observability backend
- `monolog_enabled` configuration option (defaults to `true`) — disable with `monolog_enabled: false` when Monolog is not used
- `monolog/monolog` added to `suggest` in `composer.json`
- Auto-detection: processor is only registered when `monolog/monolog` is installed (no error if absent)
- 250 unit tests with 640 assertions (up from 241/622)

## [1.2.1] - 2026-03-12

### Added

- **`traceway.distributed_trace_id` span attribute** — captures the `traceway-trace-id` HTTP header on request spans, enabling distributed trace correlation across services
- `open-telemetry/exporter-otlp` and `php-http/guzzle7-adapter` added to `suggest` in `composer.json` for clearer onboarding

## [1.2.0] - 2026-03-12

### Added

- **Console command auto-instrumentation** — SERVER spans for every `bin/console` command with `process.command`, `process.command.args`, `process.exit_code`, and exception recording
- `console_enabled` and `console_excluded_commands` configuration options
- `symfony/console` added to `require` dependencies
- `ConsoleSubscriber` with `ConsoleEvents::COMMAND`, `ERROR`, and `TERMINATE` hooks
- **Cache pool auto-instrumentation** — INTERNAL spans for `get()` (with hit/miss detection), `delete()`, `clear()`, and `invalidateTags()` operations on all `cache.pool` tagged services
- `cache_enabled` and `cache_excluded_pools` configuration options
- `CacheTracingPass` compiler pass decorates all non-abstract cache pools; tag-aware pools get `TraceableTagAwareCachePool`
- **Twig template auto-instrumentation** — INTERNAL spans for every template render with nested template support (includes, extends)
- `twig_enabled` and `twig_excluded_templates` configuration options for excluding framework templates (e.g. `@WebProfiler/`, `@Debug/`)
- `OpenTelemetryTwigExtension` using Twig's `ProfilerNodeVisitor` to hook into template rendering
- `twig/twig` and `symfony/cache` added to `suggest` and `require-dev` dependencies
- **Messenger PRODUCER spans** — dispatch side now creates a PRODUCER span with `messaging.system`, `messaging.operation.type=publish`, and `messaging.message.class` attributes, giving full lifecycle visibility (publish → process); consume side now also records `messaging.destination.name` from the transport
- **HttpClient `url.path` and `url.scheme` attributes** — CLIENT spans now include parsed URL path and scheme for consistent filtering
- **HttpClient `http.response.body.size` tracking** — `TracedResponse` records response body size from Content-Length header or actual content
- **Doctrine `DbSpanBuilder`** — shared span-building logic extracted from `TraceableConnection` and `TraceableStatement`, eliminating code duplication
- 241 unit tests with 622 assertions (up from 172/419)

### Changed

- `OpenTelemetryTwigExtension` now uses `spl_object_id()` for span matching instead of stack-based template name matching — eliminates mismatch edge cases with duplicate template names
- `TraceableCachePool` validates `CacheInterface` in constructor instead of at method call time — misconfiguration fails early
- `Tracing`/`TracingInterface` `$kind` parameter uses `SpanKind::KIND_*` PHPDoc type instead of `@phpstan-ignore`
- `HttpClientTracingPass` adds `\assert(\is_string($tracerName))` for type safety, consistent with `CacheTracingPass`
- `OpenTelemetryMiddleware` dispatch path now wraps in a PRODUCER span instead of silently injecting context

### Fixed

- `ConsoleSubscriber` scope leak — `__destruct` guard ensures scope is detached when `TERMINATE` event never fires (e.g. fatal error, `exit()` in command)
- `TraceableConnection` and `TraceableStatement` now cache the tracer instance instead of resolving it on every query
- `OpenTelemetryTwigExtension` `__destruct` guard drains spans in LIFO order on shutdown, preventing scope leaks from unmatched `enter()`/`leave()` calls
- `url.query` attribute now omitted when query string is absent instead of being set to `null`

## [1.1.0] - 2026-03-16

### Added

- **Doctrine DBAL auto-instrumentation** — CLIENT spans for every database query with current OTel semantic conventions (`db.system.name`, `db.operation.name`, `db.namespace`, `db.query.text`, `server.address`, `server.port`)
- SQL template recording enabled by default (uses `?` placeholders, never includes parameter values)
- Transaction tracing (`BEGIN`, `COMMIT`, `ROLLBACK` spans)
- Prepared statement tracing via `TraceableStatement`
- `doctrine_enabled` and `doctrine_record_statements` configuration options
- Auto-detection of database system (MySQL, PostgreSQL, SQLite, SQL Server, Oracle)
- Exception recording on query failures
- Backward-compatible Datadog attributes (`db.system`, `db.statement`, `db.operation`, `db.name`) alongside current OTel conventions
- `url.query` attribute on HTTP spans for query parameter tracing
- Code coverage reporting via Codecov in CI
- Codecov badge in README

### Changed

- Upgraded to PHPStan 2.x level 10 (from 1.x level 9) with proper type narrowing
- Migrated from deprecated `TraceAttributes` to `Attributes\*` / `Incubating\Attributes\*` interfaces
- Updated `messaging.operation` to `messaging.operation.type` (current OTel spec)
- `TracedResponse` now finalizes span with status code from `getHeaders()`, `getContent()`, and `toArray()` with defensive try/catch around `getStatusCode()`
- `TraceableHttpClient::reset()` clears cached tracer
- UTF-8 safe SQL truncation in span names via `mb_substr()`
- Replaced `strtok()` with stateless `preg_match()` in `SqlOperationExtractor::extract()`
- Clarified `doctrine_record_statements` config description for raw SQL safety
- Dedicated `TracedResponseTest` covering getInfo, getInnerResponse, getSpan, throw=false, toArray(false), and __destruct
- `OpenTelemetryBundleTest` for getPath(), build(), and VERSION constant
- `HeadersPropagationSetterTest` and `ResponsePropagationSetterTest` unit tests
- Sub-request INTERNAL span tests, incoming trace context propagation tests, `service.version` attribute test
- `ConsumedByWorkerStamp` consume test, empty trace context stamp test
- Doctrine extension registration tests (`doctrine_enabled`, `doctrine_record_statements`, tracer name wiring)
- Extension `prepend()` tests for Messenger middleware auto-registration
- Malformed URL fallback test, REQUEST_TIME_FLOAT start timestamp test
- 172 unit tests with 419 assertions (up from 58/131)

## [1.0.1] - 2026-03-15

### Added

- GitHub Actions CI workflow (PHPStan + PHPUnit across PHP 8.1/8.2/8.4 and Symfony 6.4/7.4/8.0)
- Packagist version and downloads badges in README
- `.editorconfig` for consistent formatting
- `CONTRIBUTING.md` with setup instructions and coding standards

### Fixed

- PHPUnit bootstrap path for standalone repo (`vendor/autoload.php`)
- `.gitattributes` now excludes CI, changelog, and contributor docs from Composer installs

## [1.0.0] - 2026-03-13

### Added

- Automatic HTTP tracing with SERVER spans, route templates, and semantic conventions
- HttpClient instrumentation with CLIENT spans and W3C Trace Context propagation
- Symfony Messenger instrumentation with CONSUMER spans and trace context across transports
- Response propagation (Server-Timing, traceresponse headers)
- `Tracing` helper for one-liner manual span creation via `TracingInterface`
- Body size attributes (`http.request.body.size`, `http.response.body.size`)
- Client IP recording (`client.address`) with GDPR toggle
- Bundle version tracking (`service.version`)
- Sub-request support (INTERNAL spans)
- Exception recording with status and message
- Configurable excluded paths, error status threshold, and per-feature toggles
- Messenger root spans for task-oriented backends (Traceway, Sentry)
- 58 unit tests with 131 assertions

[Unreleased]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v4.2.1...HEAD
[4.2.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v4.2.0...v4.2.1
[4.2.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v4.1.0...v4.2.0
[4.1.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v4.0.0...v4.1.0
[4.0.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.6.0...v4.0.0
[3.6.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.5.0...v3.6.0
[3.5.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.4.1...v3.5.0
[3.4.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.4.0...v3.4.1
[3.4.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.3.0...v3.4.0
[3.3.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.2.0...v3.3.0
[3.2.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.1.0...v3.2.0
[3.1.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.0.2...v3.1.0
[3.0.2]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.0.1...v3.0.2
[3.0.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v3.0.0...v3.0.1
[3.0.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v2.2.1...v3.0.0
[2.2.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v2.2.0...v2.2.1
[2.2.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v2.1.0...v2.2.0
[2.1.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.9.0...v2.0.0
[1.9.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.8.0...v1.9.0
[1.8.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.7.0...v1.8.0
[1.7.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.6.1...v1.7.0
[1.6.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.6.0...v1.6.1
[1.6.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.5.0...v1.6.0
[1.5.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.4.4...v1.5.0
[1.4.4]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.4.3...v1.4.4
[1.4.3]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.4.2...v1.4.3
[1.4.2]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.4.1...v1.4.2
[1.4.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.4.0...v1.4.1
[1.4.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.3.3...v1.4.0
[1.3.3]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.3.1...v1.3.3
[1.3.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.2.1...v1.3.0
[1.2.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/releases/tag/v1.0.0
