# OpenTelemetry Semantic Conventions

The bundle targets [OpenTelemetry semantic conventions][semconv] **1.46.0**.
Its tracers and meters report `https://opentelemetry.io/schemas/1.46.0` as the
instrumentation scope schema URL. If you're updating saved queries, start
with the attribute names below and review the [4.3 migration notes][upgrade].

## Conformance

The [conformance scenario][scenario] runs a Symfony application and sends
traces, metrics and logs to [OpenTelemetry Weaver][weaver]. The repository
checks that expected spans and metrics arrived and fails on unexplained
violations. Known application and framework attributes have explicit
exceptions in [the checker][checker].

The check covers the scenario's output. It can't establish that every
combination of transport, driver and configuration conforms. The separate
[GenAI conventions][genai] 0.1.0 and Pyroscope profiles are outside the
scenario. See the [verification results][results] for the exact coverage.

## HTTP

| Question | Incoming request | Outgoing call |
| --- | --- | --- |
| How is the span named? | Method and route template, such as `GET /books/{id}`. An unmatched request keeps the method alone. | Method, such as `GET`. |
| Where is the URL? | `url.scheme`, `url.path` and `url.query` when present | `url.full` with credential and query redaction |
| What happens on HTTP 404? | A handled 404 leaves the span status unset. The exception event can still be recorded. | The span has error status. |
| What happens on HTTP 500? | The default threshold marks the span as an error. | The span has error status. |

The bundle uses the router's template for `http.route`. If it can't resolve
a template, it omits the attribute. This keeps individual book IDs out of
route groups. Unknown methods use `_OTHER` for `http.request.method`.

Failures carry `error.type` where applicable. A canceled client request
doesn't count as a failure. Network addresses, peer ports and protocol
versions depend on the transport. A plain PSR-18 interface doesn't expose
peer socket details.

The server duration includes sending the response. Server metrics omit
`server.address` and `server.port` because the request's Host header can
introduce arbitrary values. See the [HTTP span specification][http] and
[metric dimensions][metrics].

## Database

Doctrine uses the stable database keys. Version 4.0 removed the legacy
names after a transition in 3.x. Use the [database migration table][db-upgrade]
to update queries that still depend on them.

| Attribute | How the bundle obtains it |
| --- | --- |
| `db.system.name` | Database driver and connection metadata |
| `db.namespace` | Database name when available |
| `db.query.summary` | Operation and tables extracted from the SQL tokens |
| `db.operation.name` | Parsed SQL operation |
| `db.collection.name` | Table name for a statement involving one table |
| `db.stored_procedure.name` | Procedure name for supported `CALL` or `EXEC` statements |
| `db.response.status_code` | SQLSTATE for PostgreSQL or the vendor error number when available on supported drivers |
| `db.query.text` | Omitted by default. [Statement capture][db] can record masked or raw SQL. |

For example, a join between `books` and `authors` can produce the summary
`SELECT books authors`. The bundle can extract these names even when SQL
text capture is off. Operation and collection names are derived from the
statement, a bundle-specific choice to support grouping in dashboards.

## Messaging and Console

Messaging conventions are still evolving. Use `messaging.system.name` for
Messenger, Scheduler and Mailer. The [broker mapping][brokers] lists
recognized transports. The fallback values are `symfony_messenger`,
`symfony_scheduler` and `symfony_mailer`.

| Operation | Bundle behavior | Reason |
| --- | --- | --- |
| Messenger dispatch | `send ImportCatalog` | Group work by message class even when a queue handles several message types. |
| Messenger receipt | Continue the producer's trace by default. Use `root_spans` or [`TraceStamp`][stamp] for a linked trace. | Follow an operation through a queue or inspect each job independently. |
| RabbitMQ delivery | Capture [`rabbitmq.destination.routing_key`][rabbit] only when enabled. | Routing keys can contain sensitive identifiers. |
| Console | Use the Symfony command name, such as `app:import`, on an `INTERNAL` span. | Distinguish commands that share the same PHP executable. |

In a mixed-version deployment, `legacy_messaging_system: true` temporarily
adds the deprecated `messaging.system` attribute. It also restores the
`messaging.operation.type` label on message counters and processing
duration. Use `messaging.operation.name` in queries across all
[messaging metrics](metrics.md#messenger). The client duration
histogram retains both operation labels by default.

## Logs and Exceptions

Exported records follow the [OpenTelemetry logs data model][logs]. Each
Monolog channel has its own instrumentation scope. The active span supplies
trace context. The bundle uses Monolog's original level name as severity
text and maps levels to severity numbers. For example, `notice` maps to
`INFO2` and `critical` maps to `ERROR2`.

An exception in the log context can populate `exception.type`,
`exception.message` and `exception.stacktrace`. Introspection data can add
`code.file.path`, `code.line.number` and `code.function.name`.

The [OpenTelemetry exception migration][exceptions] lets you move
instrumentation exceptions from span events to log records. Set
`OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN` in the environment of your PHP
processes and restart workers after changing it.

| Value | Span event | Exception log |
| --- | --- | --- |
| Unset or unrecognized | Yes | No |
| `logs/dup` | Yes | Yes |
| `logs` | No | Yes |

Start with `logs/dup` and check that the SDK exports logs and your backend
can find the `exception` event by trace ID. Then switch to `logs`. The
instrumentation uses the OpenTelemetry logger provider directly, so
Monolog export is optional. Without an active log exporter, `logs` leaves
you with no exported exception detail from this instrumentation.

The signal choice preserves the span's status and `error.type` rules.
[HTTP exception filters][request] still apply. If the Monolog bridge and
instrumentation see the same exception object on the same trace, the
first log carries the exception details. The application log message is
preserved. Review [field redaction](privacy.md#masking-fields) before
exporting either signal.

## Bundle-Specific Attributes

Use these fields for Symfony questions that aren't covered by a registered
convention.

| Attribute or prefix | Purpose |
| --- | --- |
| `console.command`, `kernel.event`, `twig.template` | Command, kernel stage or template |
| `cache.*`, `traceway.cache.*` | Cache operation details and aggregate hit and miss counts |
| `scheduler.*`, `messaging.message.class`, `messenger.retry_count` | Scheduled work, message types and retries |
| `traceway.messaging.queue.duration` | Estimated seconds from dispatch to processing |
| `traceway.lock.*` | Lock mode, blocking behavior and acquisition result |
| `traceway.rate_limiter.*` | Token count and decision on [named limiters](integrations.md#rate-limiter) |
| `traceway.notifier.recipient_count` | Number of recipients passed to [Notifier](integrations.md#notifier) |
| `traceway.db.*`, `traceway.spans_dropped` | Query totals, diagnostic detail and limits |
| `traceway.api_platform.*` | Resolved API operation and resource metadata |
| `traceway.workflow.*` | Workflow and transition names on completed transitions |
| `traceway.security.*` | Authentication and impersonation event names |
| `traceway.distributed_trace_id` | Application-supplied distributed trace identifier |

## Known Limitations

- **Scoped clients on Symfony 6.4.** A failure before the transport resolves
  a relative URL can leave `server.address` and `url.full` unavailable.
  On Symfony 7 and 8 the tracing decorator sees the resolved URL.
- **Redirects and retries.** Redirects followed inside Symfony HttpClient's
  transport share a span. Symfony's retry wrapper and Guzzle's redirect or
  retry middleware can expose individual attempts with
  `http.request.resend_count`. Check the [Guzzle middleware order][clients].
- **SQL parsing.** The tokenizer handles common statements. Complex
  dialect-specific syntax can yield an incomplete summary. DDL spans use
  the operation alone.
- **Synchronous messages.** A message handled entirely in-process can
  produce a `PRODUCER` span because sender selection happens after tracing
  starts. The sent-message counter requires an actual transport send.

## Updating the Target Version

When maintaining the bundle, update `OpenTelemetryBundle::SCHEMA_URL` and
its test together. Run the [Weaver scenario][scenario] against the intended
registry version, review the differences and document changes to emitted
names or values in the changelog.

[semconv]: https://opentelemetry.io/docs/specs/semconv/
[upgrade]: 4.3.md#before-upgrading
[scenario]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/README.md#conformance
[weaver]: https://github.com/open-telemetry/weaver
[checker]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/conformance/check.php
[genai]: https://github.com/open-telemetry/semantic-conventions-genai
[results]: 4.4.md#collector-and-semantic-conventions
[http]: https://opentelemetry.io/docs/specs/semconv/http/http-spans/
[metrics]: metrics.md#what-gets-measured
[db-upgrade]: ../UPGRADE-4.0.md#database-span-attributes
[db]: configuration.md#doctrine-dbal
[brokers]: 4.3.md#messenger
[stamp]: configuration.md#one-message-at-a-time
[rabbit]: https://opentelemetry.io/docs/specs/semconv/messaging/rabbitmq/
[logs]: https://opentelemetry.io/docs/specs/otel/logs/data-model/
[request]: configuration.md#request-details
[clients]: configuration.md#using-a-custom-guzzle-handler
[exceptions]: https://opentelemetry.io/docs/specs/semconv/exceptions/exceptions-logs/
