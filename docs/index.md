# Documentation

Pure-PHP OpenTelemetry instrumentation for Symfony. Supports PHP 8.1+ on Symfony 6.4 LTS / 7.x / 8.x. No C extension required.

See the [4.3 upgrade guide and verification results](4.3.md) for diagnostics, profiles, sampling controls and new defaults.

## What gets traced

| Component | Span Kind | What's captured |
|---|---|---|
| **HTTP requests** | SERVER | Route templates (`GET /api/items/{id}`), status codes, body sizes, client IP, network peer, exceptions, sub-requests |
| **Console commands** | INTERNAL | Command name, arguments with their values redacted, pid, exit code, exceptions |
| **HttpClient** | CLIENT | Outgoing requests with W3C context propagation, OTLP endpoint auto-excluded, re-entrance guard |
| **PSR-18 clients** | CLIENT | Plain `Psr\Http\Client\ClientInterface` services are decorated, such as an SDK's own client or one built by discovery. Multi-interface clients like Symfony's `Psr18Client` are left alone because their transport is traced already. Same attributes and exclusions as HttpClient |
| **Guzzle** | CLIENT | Handler-stack middleware added to every `GuzzleHttp\Client` service without its own handler. One span, and with metrics on one measurement, per attempt with `http.request.resend_count` across redirects and retries |
| **Messenger** | PRODUCER/CONSUMER | Message class, transport, broker, elapsed time since dispatch, retry count, the outcome of each message in a batch, W3C context propagation across async boundaries |
| **Scheduler** | CONSUMER | The task that ran (the service behind `#[AsCronTask]`, the command), schedule name, trigger, next-run, cancellation marker. Requires `symfony/scheduler` |
| **Mailer** | PRODUCER + CLIENT | `create` span on `MailerInterface::send`, `send` span on the transport. Recipient count, message-id, `X-Transport` routing |
| **Doctrine DBAL** | CLIENT | Operations and tables (`SELECT orders customers`), SQL (opt-in, optionally sanitized), transactions, failed connections, db system/namespace auto-detection. DBAL 3.6+ and 4.x CI-tested |
| **Cache** | INTERNAL | `get` (hit/miss), `delete`, `clear`, `invalidateTags` with pool name, tag-aware pools included. Enable `traces.cache.psr6` for PSR-6 operations. Keys and tags are redacted by default. Requires `symfony/cache` |
| **Twig** | INTERNAL | Template name, nested includes. Requires `twig/twig` |
| **Symfony AI** | CLIENT + INTERNAL | Model calls with provider, model, token usage, finish reason and time to the first chunk, streamed ones included; agents and the tools they call. Prompts and answers are opt-in. Requires `symfony/ai-bundle` 1.0. See [Symfony AI](configuration.md#symfony-ai) |
| **HTTP kernel** (opt-in) | INTERNAL | One span per kernel event (`kernel.request`, `kernel.controller`, `kernel.response`…) and one for the controller, under the request span. See [Kernel tracing](configuration.md#kernel-tracing) |
| **Monolog** | — | Inject `trace_id`, `span_id` + `trace_flags` into every log record. Opt-in OTel Logs API export with per-channel scope |

The request, command or message span also carries what its statements and cache reads add up to: `traceway.db.query.count`, `traceway.db.query.duration`, `traceway.cache.hits` and `traceway.cache.misses`, so an N+1 shows without opening the trace.

Also: [links to the trace](configuration.md#links-to-the-trace) in the web profiler and in Twig, [semantic-conventions conformance](semantic-conventions.md), and the trace context in a `Server-Timing` response header for browser instrumentation. The SDK sends no response header by default: install `open-telemetry/opentelemetry-propagation-server-timing` and set `OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS=servertiming`.

## Guide

- [Configuration](configuration.md) — full reference plus environment variables
- [Semantic conventions](semantic-conventions.md) — conformance statement, deviations, limitations
- [Metrics](metrics.md) — instrument list, manual metrics, exemplars
- [AWS X-Ray](aws-xray.md) — `propagator` / `id_generator` keys, ADOT setup
- [Doctor](doctor.md) — `traceway:doctor` command, JSON CI output, custom checks
- [Performance](performance.md) — overhead, sampling, exporter choice
- [Symfony 8.2 production test results](production-test-results.md) — worker memory, export latency, failure handling and conformance

## Project

- [Changelog](../CHANGELOG.md)
- [Upgrade from v1.x](../UPGRADE-2.0.md)
- [Contributing](../CONTRIBUTING.md)
- [Deployment notes](../DEPLOYMENT.md)
- [Issues](https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues)
- [License](../LICENSE) (MIT)
