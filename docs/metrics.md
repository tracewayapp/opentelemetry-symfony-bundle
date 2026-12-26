# Recording Metrics

If you want to know how long a typical catalog search takes, start with the
HTTP server duration histogram. A trace explains one slow request. The
histogram shows how often requests are slow across the whole application.

## Enable Metrics

Configure the [OTLP exporter][install] and make sure the receiver accepts
metrics. Then select the integrations you want to measure.

```dotenv
# .env.local
OTEL_METRICS_EXPORTER=otlp
```

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    metrics:
        enabled: true
        http_server:
            enabled: true
            excluded_paths: ['/health']
        doctrine:
            enabled: true
```

Send a few requests to a route that runs a query. In your backend, filter
by `service.name` and look for `http.server.request.duration` and
`db.client.operation.duration`. For a persistent worker, allow time for
[the next flush][flush].

`metrics.enabled` registers `MeterRegistryInterface` for [custom metrics][manual].
Every built-in integration has its own switch. The default `meter_name` is
`opentelemetry-symfony`. Keep the application name in `OTEL_SERVICE_NAME`.

## What Gets Measured

The tables use `s` for seconds and `By` for bytes. Histograms describe a
distribution, counters add up events and an up/down counter can also
decrease. The bundle follows the [HTTP][http], [database][db] and
[messaging][messaging] metric conventions.

### HTTP Server

Set `metrics.http_server.enabled` to measure main requests. The duration
includes subrequests and sending the response, including streamed content.

| Instrument | Kind | Unit |
| --- | --- | --- |
| `http.server.request.duration` | Histogram | `s` |
| `http.server.active_requests` | Up/down counter | `{request}` |
| `http.server.request.body.size` | Histogram | `By` |
| `http.server.response.body.size` | Histogram | `By` |

Active requests carry `http.request.method` and `url.scheme`. The histograms
add `http.route`, `http.response.status_code`, `network.protocol.version`
and `error.type` when available. Body sizes use `Content-Length`.

Server metrics omit the client-controlled host and port to limit the number
of time series. Set `metrics.http_server.excluded_paths` independently of
the tracing exclusions. For example, you can measure a health check without
keeping its trace.

### HTTP Client (Outgoing Requests)

Enable `metrics.http_client.enabled` and use `excluded_hosts` to skip named
hosts. The generic OTLP endpoint is excluded automatically.

| Instrument | Kind | Unit | Measurement |
| --- | --- | --- | --- |
| `http.client.request.duration` | Histogram | `s` | Time spent on the attempt |
| `http.client.request.body.size` | Histogram | `By` | Known content length or a string body |
| `http.client.response.body.size` | Histogram | `By` | Known content length or a fully read body |

Dimensions include `http.request.method`, `server.address`, `server.port`,
`url.scheme`, `http.response.status_code`, `network.protocol.version` and
`error.type` where applicable.

Guzzle and PSR-18 clients need their respective [client instrumentation][clients]
to be installed. Retries visible to the middleware produce a measurement
per attempt. A decorated PSR-18 client wrapping another instrumented client
records the operation once.

### Doctrine DBAL

Enable `metrics.doctrine.enabled` to record `db.client.operation.duration`,
a histogram in seconds. It covers queries, prepared statement execution,
transactions and failed attempts to connect or prepare a statement.

Use `db.system.name`, `db.namespace`, `server.address` and `server.port` to
identify the database. Group operations by `db.operation.name`,
`db.query.summary` or, for a single table, `db.collection.name`. Failures
can include `error.type` and `db.response.status_code`. SQL text remains
outside the metric even when you capture it on spans.

### Messenger

Enable `metrics.messenger.enabled` for the default bus. Set
`metrics.messenger.all_buses: true` to cover every bus.

| Instrument | Kind | Unit | Recorded when |
| --- | --- | --- | --- |
| `messaging.process.duration` | Histogram | `s` | A consumer finishes processing |
| `messaging.client.consumed.messages` | Counter | `{message}` | A message is processed |
| `messaging.client.operation.duration` | Histogram | `s` | A message is sent to a transport |
| `messaging.client.sent.messages` | Counter | `{message}` | A transport receives a dispatch |

Both paths use `messaging.system.name`, `messaging.operation.name`,
`messaging.destination.name` when known and `error.type` on failure.
In 4.4, only the client duration histogram also carries `messaging.operation.type`.
Use `messaging.operation.name` to filter the counters and processing duration.
During the [migration][upgrade], `open_telemetry.legacy_messaging_system`
restores the previous metric labels and `messaging.system`.

`excluded_queues` matches transport names on receipt and sender aliases on
dispatch. The sender class is the fallback when no alias is available. A
message sent to two included transports contributes two send measurements.
A synchronous handler with no transport contributes none. Batch consumers
count each message when the handler acknowledges or rejects it.

#### Messenger Workers

Enable `worker` on the producers and consumers to see how long messages
wait and what happens when a handler fails. This works with tracing disabled.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    metrics:
        enabled: true
        messenger:
            enabled: true
            worker: true
            excluded_queues: ['low_priority']
```

These additional instruments use the bundle's `traceway.` prefix. Group
them by `messaging.destination.name` to see the receiving transport. The
memory gauge covers the whole process and has no transport label.

| Instrument | Kind | Unit | Measurement |
| --- | --- | --- | --- |
| `traceway.messaging.queue.duration` | Histogram | `s` | Time from the original dispatch to the start of each attempt |
| `traceway.messaging.consumers.active` | Up/down counter | `{consumer}` | Workers listening on each transport |
| `traceway.messaging.messages.in_flight` | Up/down counter | `{message}` | Messages still being handled or awaiting a batch acknowledgement |
| `traceway.messaging.messages.failed` | Counter | `{message}` | Failed attempts, including those that will be retried |
| `traceway.messaging.messages.retried` | Counter | `{message}` | Messages successfully sent for retry |
| `traceway.messaging.messages.dead_lettered` | Counter | `{message}` | Successful sends by Symfony's failure transport listener |
| `traceway.messaging.worker.memory` | Gauge | `By` | PHP memory in use at worker start and on each loop, including idle loops |

If a handler fails twice and the second attempt sends the message to the
failure transport, you get two failures, one retry and one dead letter.
Without a failure transport, the dead-letter count stays unchanged.

Queue time includes intentional delays, earlier attempts and retry backoff.
Keep the hosts' clocks synchronized. The histogram skips deliveries with
missing, invalid or future dispatch timestamps. Custom serializers must
preserve `TraceContextStamp` or the `traceway-sent-at` header when using
Symfony's interop serializer.

Queue time and messages in flight follow the selected buses. Symfony reports
worker lifecycle and delivery outcomes across all buses. Use
`excluded_queues` to omit transports from both. A worker listening only on
excluded transports also skips memory measurements.

### Mailer (Outbound Transport Sends)

Enable `metrics.mailer.enabled` to measure delivery. Filter the two send
instruments in the Messenger table by `messaging.system.name=symfony_mailer`.
Both operation attributes are `send`. When present, `X-Transport` supplies
the destination name. Failures include `error.type`.

The measurement runs inside the transport span. With exemplars enabled
in your SDK and backend, you can follow a data point to a sample trace.

### Symfony AI

Enable `metrics.ai.enabled` with `symfony/ai-bundle` 1.0. The instruments
follow the [GenAI conventions][genai] 0.1.0, which are still evolving.

| Histogram | Unit | Measurement |
| --- | --- | --- |
| `gen_ai.client.inference.duration` | `s` | Model call through the final response chunk |
| `gen_ai.client.inference.time_to_first_chunk` | `s` | Time until the first streamed chunk |
| `gen_ai.client.inference.operation.input_tokens` | `{token}` | Input tokens per call |
| `gen_ai.client.inference.operation.output_tokens` | `{token}` | Output tokens per call |
| `gen_ai.client.embeddings.duration` | `s` | Embedding request |
| `gen_ai.client.embeddings.operation.input_tokens` | `{token}` | Input tokens per embedding request |
| `gen_ai.invoke_agent.duration` | `s` | Agent execution including model calls and tools |
| `gen_ai.execute_tool.duration` | `s` | Tool execution |

For totals, use the counters under `gen_ai.client.inference.usage.` with
the suffixes `input_tokens`, `output_tokens`, `cache_read.input_tokens`,
`cache_write.input_tokens` and `reasoning.output_tokens`. Each uses the
`{token}` unit. A provider may report only some of these counts.

Model calls identify the operation, provider and requested and returned
models. Agents and tools carry their names. Failures add `error.type`.
Where `gen_ai.token.modality` is present its value is `unknown` because
Symfony AI doesn't expose a breakdown by modality.

### Bundle Health

In 4.3, set `metrics.health: true` alongside `metrics.enabled: true`.
The `traceway.instrumentation.events` counter uses `{event}` as its unit.
Group it by [`traceway.reason`][health] to distinguish dropped spans,
transport failures and instrumentation errors.

Use `export.failure` for failed export attempts, `export.suppressed`
for batches dropped during a cooldown and `export.recovered` for the
first successful probe. Recovery is counted once for a shared Collector
marker. A failed metrics receiver can prevent its own outage counters
from reaching you. Check the [production diagnostics](doctor.md) as well.

## Manual Metrics

Inject `MeterRegistryInterface` into a service. For example, count catalog
searches with and without results. The two possible outcomes keep the number
of series small even if every search term is different.

```php
// src/Catalog/SearchMetrics.php
namespace App\Catalog;

use Traceway\OpenTelemetryBundle\Metrics\MeterRegistryInterface;

final class SearchMetrics
{
    public function __construct(
        private readonly MeterRegistryInterface $metrics,
    ) {
    }

    public function record(int $resultCount): void
    {
        $counter = $this->metrics->counter(
            'catalog.searches',
            unit: '{search}',
            description: 'Catalog searches by outcome',
        );

        $counter->add(1, [
            'outcome' => $resultCount > 0 ? 'found' : 'empty',
        ]);
    }
}
```

The registry also provides `histogram()`, `upDownCounter()` and `gauge()`.
It caches instruments by type, name and unit until reset. With metrics
enabled but no active SDK provider, the instruments accept calls without
exporting data.

Avoid free-form searches, URLs, user IDs and anonymous class names as
metric attributes. Each unique attribute combination can create a series.

## When Measurements Are Exported

The SDK collects measurements when the meter provider is flushed or shut
down. The bundle supplies the lifecycle hooks that persistent workers need.

| Runtime | Export opportunity |
| --- | --- |
| PHP-FPM or a one-off console command | PHP request or script shutdown |
| Persistent HTTP worker | `kernel.terminate` |
| Console command in a reused runtime | `console.terminate` |
| Messenger consumer | `WorkerRunningEvent`, including idle loops |

The first flush hook is skipped. The SDK shutdown hook covers short-lived
requests. If the runtime reaches a second hook, the bundle can flush and
then waits for the interval before flushing again. Rebuilding the service
container doesn't reset that schedule. If you construct the meter provider
yourself, register a shutdown handler.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    metrics:
        enabled: true
        flush:
            enabled: true
            interval: 30
```

`interval` is in **seconds**. Leaving it unset uses
`OTEL_METRIC_EXPORT_INTERVAL` in **milliseconds**, which defaults to 60,000.
A shorter interval increases export traffic. Zero requests an export on
every eligible hook, even in an idle consumer. The interval is checked when
a hook fires, so an idle HTTP worker can wait longer than the configured time.

### Choosing a Temporality

Temporality describes the time period covered by a measurement. Consider a
worker that handles three requests followed by two more. A cumulative
counter reports 3 and then 5. A delta counter reports 3 and then 2.

| `metrics.temporality` | Behavior |
| --- | --- |
| `null` (default) | Leave the SDK preference unchanged. |
| `auto` | Prefer delta for PHP-FPM, CGI, mod_php, LiteSpeed, the built-in PHP server and FrankenPHP outside worker mode. Keep the SDK preference for long-running workers. |
| `delta` | Report changes since the previous collection. |
| `cumulative` | Report running totals. Idle streams can appear again on each export. |
| `lowmemory` | Request the exporter's low-memory preference. The PHP exporter's synchronous counters and histograms can use delta while observable instruments remain cumulative. |

An explicit `OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE` takes
precedence. Apply the setting before the SDK builds its meter provider.
For a backend that expects cumulative data, check whether your Collector
needs a delta-to-cumulative processor.

### One Instance Identity per Worker

If two workers write cumulative counts to the same time series, the total
can appear to fall whenever the backend switches writers. Give each writer
a distinct `service.instance.id`. Enable the SDK detector in your worker
environment, preserving the other detectors your application needs.

```dotenv
OTEL_PHP_DETECTORS=env,host,os,process,service_instance
```

Alternatively, set `service.instance.id` in `OTEL_RESOURCE_ATTRIBUTES` when
your platform supplies a unique value per writer. A pod name alone won't
distinguish multiple workers inside the same pod.

PHP-FPM rebuilds SDK state on each request. Generating a new identity for
every request creates many series. Consider `auto` if your receiver accepts
delta. Run [the doctor command][doctor] to check your settings and inspect
the resource attributes that reach the backend.

[install]: ../README.md#installation
[flush]: #when-measurements-are-exported
[manual]: #manual-metrics
[http]: https://opentelemetry.io/docs/specs/semconv/http/http-metrics/
[db]: https://opentelemetry.io/docs/specs/semconv/database/database-metrics/
[messaging]: https://opentelemetry.io/docs/specs/semconv/messaging/messaging-metrics/
[clients]: configuration.md#outgoing-http-beyond-symfony-httpclient
[upgrade]: 4.3.md#before-upgrading
[genai]: https://github.com/open-telemetry/semantic-conventions-genai
[health]: 4.3.md#health-metrics
[doctor]: doctor.md
