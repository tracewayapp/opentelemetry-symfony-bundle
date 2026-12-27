# Monitoring Symfony with Grafana and Prometheus

Use the [Grafana dashboard][dashboard] to check request volume, latency,
HTTP errors and Messenger activity together. If requests are fast but orders
arrive late, compare **Queue time** with **Processing time**. A rise in queue
time alone points you toward consumer capacity, scheduled delays or retries.

The [example configuration][examples] runs the OpenTelemetry Collector,
Prometheus and Grafana on one host. It sends metrics over OTLP/HTTP and
uses classic Prometheus histograms. If you already have these services,
[check your labels](#check-the-metric-names-and-labels) before importing
the dashboard or enabling the alerts.

## Send Metrics to the Collector

Follow the [installation guide](../README.md#installation) to configure the PHP SDK
and OTLP exporter. Set the metrics endpoint separately so your traces and
logs can keep their existing destinations.

```dotenv
# .env.local
OTEL_SERVICE_NAME=shop
OTEL_METRICS_EXPORTER=otlp
OTEL_EXPORTER_OTLP_METRICS_PROTOCOL=http/protobuf
OTEL_EXPORTER_OTLP_METRICS_ENDPOINT=http://127.0.0.1:4318/v1/metrics
```

Give each long-running worker a distinct `service.instance.id`. For example,
set `OTEL_RESOURCE_ATTRIBUTES=service.instance.id=shop-worker-1` in the
environment of one worker and use another ID for the next. Preserve any
other resource attributes you already set. Keep the ID stable for the
lifetime of that process. Sharing an ID can merge independent counters and
make one worker's memory measurement replace another's.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    metrics:
        enabled: true
        temporality: auto
        health: true
        http_server:
            enabled: true
        messenger:
            enabled: true
            worker: true
```

Omit `messenger` if you don't use Symfony Messenger. Enable worker metrics
on producers as well as consumers so the [queue histogram](metrics.md#messenger-workers)
has a dispatch timestamp. Restart long-running workers after changing the
configuration. If the SDK starts before the bundle in PHP-FPM, set
`OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE=delta` in the PHP-FPM
environment before startup.

From `examples/monitoring/`, start the Collector Contrib distribution with
[collector.yaml][collector]. In a second terminal, start Prometheus in the
same directory with [prometheus.yml][scrape] and [alerts.yml][alerts].

```console
otelcol-contrib --config=collector.yaml
```

```console
promtool check config prometheus.yml
prometheus --config.file=prometheus.yml --web.listen-address=127.0.0.1:9090
```

For an existing deployment, merge the metrics pipeline and scrape job into
your configuration. Keep `alerts.yml` next to `prometheus.yml` or adjust
`rule_files` to match its location. The example binds the Collector to loopback.
If the services run on separate machines or in separate containers, use
private addresses and secure the connections.

With `temporality: auto`, PHP-FPM sends deltas. The Collector's
[delta-to-cumulative processor][delta] accumulates them in memory for
Prometheus. Send each stream to the same Collector replica. A restart or
eviction resets that state. Size `max_streams` for your application. The
example expires inactive exports after three minutes and forgets idle
accumulators after five. Keep the [worker flush interval](metrics.md#when-measurements-are-exported)
shorter than the export expiry.

## Check the Metric Names and Labels

Send traffic to a routed endpoint and process a few messages. After the
next export, inspect the Collector output.

```console
curl -fsS http://127.0.0.1:8889/metrics | grep -E '^http_server_request_duration_seconds_count|^traceway_messaging_'
```

The [Prometheus exporter][exporter] uses `UnderscoreEscapingWithSuffixes`.
The dashboard and alert rules expect these names.

| OpenTelemetry instrument | Prometheus series |
| --- | --- |
| `http.server.request.duration` | `http_server_request_duration_seconds_count` and `_bucket` |
| `messaging.process.duration` | `messaging_process_duration_seconds_bucket` |
| `messaging.client.consumed.messages` | `messaging_client_consumed_messages_total` |
| `traceway.messaging.queue.duration` | `traceway_messaging_queue_duration_seconds_bucket` and `_count` |
| `traceway.messaging.consumers.active` | `traceway_messaging_consumers_active` |
| `traceway.messaging.messages.in_flight` | `traceway_messaging_messages_in_flight` |
| `traceway.messaging.messages.failed` | `traceway_messaging_messages_failed_total` |
| `traceway.messaging.messages.retried` | `traceway_messaging_messages_retried_total` |
| `traceway.messaging.messages.dead_lettered` | `traceway_messaging_messages_dead_lettered_total` |
| `traceway.messaging.worker.memory` | `traceway_messaging_worker_memory_bytes` |
| `traceway.instrumentation.events` | `traceway_instrumentation_events_total` |

Attribute names follow the same conversion. For example, `http.route`
becomes `http_route`, `http.response.status_code` becomes
`http_response_status_code` and `messaging.destination.name` becomes
`messaging_destination_name`. Application errors use `error_type`.
Telemetry failures use `traceway_reason`.

The [resource mapping][mapping] sets `job` to `service.name` or
`service.namespace/service.name`, and `instance` to `service.instance.id`.
The scrape job uses [`honor_labels: true`][honor] to retain those labels
from the trusted Collector. If you see `exported_job`, check the scrape
configuration. If you changed `metrics.meter_name`, replace
`opentelemetry-symfony` in the dashboard and alert rules with your meter
name. Both filter on `otel_scope_name`.

## Import the Dashboard

1. In Grafana, add a Prometheus data source that points to your Prometheus
   server. On the same host, use `http://127.0.0.1:9090`.
2. Open **Dashboards**, choose **New** and [import][import] the
   [symfony.json][dashboard] file. Select the Prometheus data source.
3. Choose your service in the **Service** filter. Allow at least two scrapes
   with a metric present before reading its rate. Rates and percentiles use
   a rolling five-minute window.

The HTTP panels show route templates when Symfony resolves them. The 5xx
share counts server responses with status codes from 500 to 599. An idle
service has no ratio. A worker listening on two transports contributes two
active consumers. **Messages in flight** is sampled at export, so a short
handler can finish between samples. The [metrics reference](metrics.md)
explains when the bundle records each measurement.

## Tune the Alerts

The rules below are starting points. Adapt them to your traffic, queue
schedules and PHP memory limit. The **For** column shows how long the
condition must stay true before Prometheus marks the alert as firing.

| Alert | Condition | For |
| --- | --- | --- |
| `SymfonyHttpServerErrors` | More than 5% 5xx across at least 100 requests in 5 minutes | 5 min |
| `SymfonyHttpServerSlow` | HTTP p95 above 1 second with the same traffic minimum | 10 min |
| `SymfonyMessengerQueueDelay` | Queue p95 above 30 seconds across at least 20 attempts in 5 minutes | 5 min |
| `SymfonyMessengerFailures` | At least 10 failed attempts in 5 minutes | 2 min |
| `SymfonyMessengerDeadLetters` | The dead-letter counter increased in 10 minutes | 1 min |
| `SymfonyWorkerMemoryHigh` | PHP memory above 256 MiB per worker | 10 min |
| `SymfonyTelemetryExportFailures` | At least 5 export failures or suppressed exports in 5 minutes | 2 min |

Inspect **Alerts** in Prometheus. Configure [Alertmanager][alertmanager]
separately to deliver notifications. A counter's first observed value
provides a baseline, so a single dead letter before the first scrape can
go unnoticed. Use Messenger failure logs or monitor the failure transport
directly when every delivery matters. Monitor the Collector and worker
processes independently too. An unavailable exporter can prevent its own
health metrics from reaching Prometheus.

## Verify the Examples

Run [promtool's rule tests][tests] in `examples/monitoring/` after changing
a threshold. Update the expected annotations and test samples alongside it.

```console
promtool test rules alerts.test.yml
```

The integration check uses the repository's development dependencies plus
`open-telemetry/exporter-otlp`, Python 3.9 or later and Docker. In a
disposable checkout, run these commands from the repository root.

```console
composer require --dev open-telemetry/exporter-otlp:^1.3
docker pull grafana/otel-lgtm:0.44.0@sha256:9fe7517699e00adb1573b52f5c6217813b1360090629e1f115e2d9f5721a53a2
python3 examples/monitoring/tests/check.py
```

The check sends two batches of bundle measurements through the Collector,
tests the alerts, imports the dashboard into Grafana and runs each saved
query through Grafana's Prometheus data source. It uses one disposable
container with networking disabled and publishes no ports. The pinned
image includes Collector Contrib 0.167.0, Prometheus 3.17.0 and Grafana
13.4.0.

[examples]: ../examples/monitoring/
[dashboard]: ../examples/monitoring/symfony.json
[collector]: ../examples/monitoring/collector.yaml
[scrape]: ../examples/monitoring/prometheus.yml
[alerts]: ../examples/monitoring/alerts.yml
[delta]: https://github.com/open-telemetry/opentelemetry-collector-contrib/tree/main/processor/deltatocumulativeprocessor
[exporter]: https://github.com/open-telemetry/opentelemetry-collector-contrib/tree/main/exporter/prometheusexporter
[mapping]: https://opentelemetry.io/docs/specs/otel/compatibility/prometheus_and_openmetrics/
[honor]: https://prometheus.io/docs/prometheus/latest/configuration/configuration/#scrape_config
[import]: https://grafana.com/docs/grafana/latest/visualizations/dashboards/build-dashboards/import-dashboards/
[alertmanager]: https://prometheus.io/docs/alerting/latest/alertmanager/
[tests]: https://prometheus.io/docs/prometheus/latest/configuration/unit_testing_rules/
