# Migrating from Worldia InstrumentationBundle

Use this guide when moving a Symfony application from
[Worldia 3.15.0][worldia] to Traceway 4.5. Start with one staging
instance and keep a copy of its original configuration and lock file.

## Record a Baseline

1. Save a representative HTTP trace and a Messenger trace that crosses a
   transport. Include a failed operation and a database query.
2. Record the service name, resource attributes, sampling policy, exporter
   settings and propagation headers. Keep secrets in your deployment system.
3. Run `php bin/console debug:config instrumentation` locally and review
   the enabled integrations. Treat the output as sensitive.

Follow the [installation guide](../README.md#installation) in a separate
build. Remove the old bundle registration and its configuration from that
build. Check for PHP auto-instrumentation packages or custom middleware
that trace the same operations. Use one SDK provider and one instrumentor
for each operation. Restart PHP and Messenger workers after replacing the
compiled container.

## Translate the Settings

The left column uses keys under `instrumentation`. The right column uses
keys under `open_telemetry` unless it names an environment variable.

| Worldia setting | Traceway setting and migration check |
| --- | --- |
| `resource` | Set `OTEL_SERVICE_NAME` and `OTEL_RESOURCE_ATTRIBUTES`. Keep the service name stable through the rollout. |
| `tracing.request` | Review `traces.excluded_paths` and `traces.captured_request_headers`. Path exclusions match prefixes. Translate regular expressions by hand. |
| `tracing.command`, `tracing.message` | Review `traces.console.excluded_commands` and `traces.messenger.excluded_messages`. Use command names and message classes. |
| `tracing.http.propagate_by_default` | Set `traces.http_client.propagate_to` to the hosts that may receive trace headers. An empty list permits all hosts. |
| `baggage.enabled` | Select [baggage keys and hosts](diagnostics.md#share-a-value-with-a-downstream-service). Test outgoing headers and queued messages. |
| `tracing.doctrine.instrumentation`, `tracing.doctrine.propagation` | Review `traces.doctrine.enabled` and `propagate_context`. Query tracing defaults to on. SQL comments and query text default to off. |
| `tracing.cache` | Set `traces.cache.active` for a [runtime switch](configuration.md#runtime-switches). Choose `excluded_pools`, `min_duration_ms` and `misses_are_spans`. Recheck pool selection and volume. |
| `tracing.ai.content` | Leave capture off until you have reviewed [content filters](diagnostics.md#capture-ai-content-for-selected-operations). Traceway limits text in bytes. |
| `on_demand`, `profiling` | Configure [one-request diagnostics](4.3.md#authorized-request-diagnostics) and [profiling](profiling.md) separately. Rotate the token and update the request header used by operators. |
| `logging` | Log correlation defaults to on. Enable `logs.export` explicitly to send Monolog records over OTLP. |
| `metrics.request`, `metrics.message` | Enable `metrics.enabled` and select `http_server` and `messenger`. Review `metrics.flush.interval` for persistent workers. |

For example, an application that previously left Doctrine and cache
instrumentation off can start with the following settings.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        excluded_paths: ['/_fragment', '/_profiler', '/_wdt']
        kernel:
            enabled: true
            mode: controller
        console:
            excluded_commands: ['cache:clear', 'assets:install']
        doctrine: false
        cache: false
        http_client:
            propagate_to: ['inventory.internal']
        baggage:
            enabled: true
            allowed_keys: []
```

This example discards baggage at instrumented boundaries. Replace the
example hostname before deploying. Check the [full defaults](configuration.md#complete-defaults)
for other integrations, including Twig, Mailer and Scheduler.

## Verify Before Switching Traffic

Run the [CLI checks](doctor.md) with your production configuration. Start
offline. If every receiver accepts test data, repeat the last command
without `--skip-network`.

```console
$ php bin/console traceway:debug:instrumentation
$ php bin/console traceway:doctor --production --skip-network
$ php bin/console traceway:test-export --signal=all --skip-network
```

Repeat the baseline requests and compare trace parents, route names,
status codes, recording volume and sensitive fields. Update dashboards
for the [attribute names](semantic-conventions.md) and [metric units](metrics.md).
The example keeps a controller span. Its name comes from the resolved
callable, so update filters that expect `sf.controller.main`. Compare the
[span coverage and timings][comparison] for the routes
you use most.

The bundles use different Messenger stamps. Test pending messages in a
staging queue before mixing producers and consumers. Drain incompatible
queues with the old workers before switching. The built-in upgrade test
covers earlier Traceway messages only.

Route a small share of traffic to the new build. Compare latency, worker
memory and Collector rejection rates over the same interval. Keep the old
build available until the comparison is complete.

[worldia]: https://github.com/worldia/instrumentation-bundle/blob/3.15.0/docs/config-reference.md
[comparison]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/comparison/README.md
