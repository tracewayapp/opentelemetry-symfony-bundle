# Tuning Performance

Start with a route or message handler that represents your normal workload.
Measure request latency, worker time and export volume separately. A worker
can spend time exporting data after the client has received the response.

## Decide What to Measure

| Symptom | First measurement | Setting to investigate |
| --- | --- | --- |
| Most requests are fast but a few are very slow | Compare p95 and p99 with the Collector's response times. | [Flush timing][flush] |
| A single trace contains thousands of queries | Check `traceway.db.query.count` and the number of DB spans. | [Span limits][volume] |
| Exports are large | Compare payloads with and without SQL or AI content. | [Data capture][privacy] |
| A worker stays busy after responding | Measure serialization and network time separately. | [Exporter choice][export] |
| Metric storage grows faster than traffic | Count distinct attribute combinations per instrument. | [Temporality and worker identity][metrics] |

Change one setting at a time. Keep traffic, PHP extensions and the receiver
constant while comparing results.

## Checking a Release with Production Traffic

Start with a small group of application instances. Keep the previous
version running alongside them. Use separate deployment labels or
distinct `service.instance.id` values so you can compare both groups.
Keep the same PHP settings, trace sampler, export protocol and Collector.
Warm the Symfony and Twig caches and restart the workers before measuring.

1. Check that the two groups serve a comparable mix of routes and status
   codes. Use the [monitoring dashboard](monitoring.md) and your load
   balancer's request counts to spot a missing telemetry stream.
2. Compare p50, p95 and p99 latency by route, CPU per request and 5xx
   rates. Include a peak period and a quiet period. For Messenger, compare
   queue time, handler duration, retries and failures per transport.
3. Track resident memory per process and live PHP memory at similar
   request counts. Watch for repeated growth after the cache has warmed
   up, worker restarts, and Collector retries or rejected data. Compare
   spans per sampled trace on the same route.
4. Record both revisions, observation windows, sample sizes, sampling
   rates and the differences. Pause the rollout if either group is
   missing data. Roll back the candidate if it exceeds your latency,
   error or memory budget, then restart workers on the previous build.

The [local worker tests][bench]
give you a repeatable workload before deployment. Production measurements
also include your application code, infrastructure and actual traffic mix.

## Measuring an Application with Instrumentation Disabled

Use [`open_telemetry.enabled: false`](configuration.md#disabling-automatic-instrumentation)
for a comparison with automatic instrumentation removed from the container.
Keep the same PHP-FPM pool, OPcache settings and Composer dependencies.
Measure SDK autoloading separately. Composer can initialize the SDK before
Symfony reads the bundle configuration, even with `OTEL_SDK_DISABLED=true`.

The [4.4 comparison](4.4.md#php-fpm) reports both cases. Measure a
representative application route before using those figures for capacity
planning.

## Sample Incoming Traces

To record about 10% of new root traces while following incoming sampling
decisions, set these SDK variables.

```dotenv
# .env.local
OTEL_TRACES_SAMPLER=parentbased_traceidratio
OTEL_TRACES_SAMPLER_ARG=0.1
```

A remote parent can change the proportion you observe. Review which callers
can supply trace headers. Sampling affects traces independently of metrics
and log export.

With a parent-based sampler, the bundle can skip building many child spans
under a dropped parent. A custom sampler can make a different decision for
children, so the bundle leaves that decision to the sampler.

## Keeping Span Volume in Check

If one request generates a large trace, start by reducing the number of
spans it creates. You can combine a total budget with a smaller
database budget.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        excluded_paths: ['/health', '/_profiler', '/_wdt']
        max_spans_per_trace: 200
        doctrine:
            max_spans_per_trace: 50
            min_duration_ms: 5
        cache:
            min_duration_ms: 1
            misses_are_spans: true
            excluded_pools: ['cache.system']
```

The [total limit][budget] includes the main span. The main span records
`traceway.spans_dropped`. The separate database limit reports
`traceway.db.spans_dropped` on the active parent, which may be the controller
when kernel tracing is enabled.

For an application with many fast cache hits, try the 1 ms threshold
above. Misses and errors still get spans, and the main span counts hits
even when they fall below the threshold. With this setting, a query in a
cache callback appears alongside the cache span because the bundle decides
whether to record the operation when it finishes. Keep the default of
`0` if you need to see the query nested inside the cache span.

- **Frequent queries and cache reads.** Fast operations still contribute
  to the [main span's totals][totals]. Look for a high query count even
  when few queries have individual spans.
- **Large SQL statements.** Leave `record_statements` off unless you need
  the SQL. The default statement limit is 16,384 bytes after masking.
  A large `INSERT` or `IN` list can dominate the payload.
- **Background work.** Exclude repetitive message classes with
  `traces.messenger.excluded_messages`. Keep `only_with_parent` enabled for
  Doctrine and cache to avoid traces from idle polling.
- In 4.5, choose [controller mode](configuration.md#kernel-tracing) for
  one additional span per controller. Full mode also times kernel events.
  Use [request diagnostics][diagnostics] for occasional inspection.
- When profiling, measure how long workers spend in `kernel.terminate`.
  An [asynchronous upload](profiling.md#choose-when-to-wait-for-pyroscope)
  limits time spent waiting for the receiver. Track failed and unconfirmed
  deliveries alongside latency.
- **Debug scopes.** With `zend.assertions=1` the SDK can capture a backtrace
  on each scope activation. The bundle disables debug scopes outside debug
  mode unless you've already set the corresponding environment variable.

## Flush Timing

The bundle flushes traces after sending a response, at command termination
and when a Messenger worker becomes idle. Keep `traces.flush.enabled` on
when predictable latency matters.

Disabling this option leaves batching to the SDK. A later request can pay
the cost of exporting an earlier batch. In one [serial worker test][report],
that change reduced mean worker time from 3.061 to 1.449 ms and increased
p99 from 5.909 to 97.972 ms. Measure both before changing the default.

Even with termination flushing enabled, the SDK can export during a request
when a batch fills or a scheduling deadline passes. Check these SDK settings
if you observe pauses during a long request.

| Variable | Typical default | Purpose |
| --- | --- | --- |
| `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` | 512 spans | Maximum trace batch size |
| `OTEL_BSP_SCHEDULE_DELAY` | 5,000 ms | Delay before a pending trace batch is due |
| `OTEL_BLRP_SCHEDULE_DELAY` | 1,000 ms | Delay before a pending log batch is due |

Consider a nearby Collector to forward telemetry to a remote backend.
Set an appropriate export timeout and review the [outage policy][outage].
For persistent workers, configure [metric flushing][metrics] separately.

## Choosing an Exporter

The PHP OTLP exporter uses the Protobuf library for both JSON and binary
Protobuf. The native `ext-protobuf` extension can reduce serialization time.
Check the extension in the runtime serving traffic.

```console
$ php --ri protobuf
$ php bin/console traceway:doctor
```

These earlier PHP 8.5 serialization measurements illustrate the difference.
They exclude Collector latency. Use them as a starting point for a local
comparison.

| Spans | Protocol | Pure PHP | Native Protobuf |
| ---: | --- | ---: | ---: |
| 7 | `http/json` | 990 µs | 36 µs |
| 7 | `http/protobuf` | 1,240 µs | 2 µs |
| 20 | `http/json` | 1,880 µs | 67 µs |
| 20 | `http/protobuf` | 2,420 µs | 3 µs |

If both protocols are supported, try JSON first with pure PHP and binary
Protobuf with the native extension. Use the [exporter benchmark][bench]
to compare both on your hardware. The [4.3 worker measurements][results]
also include concurrent requests and a real Collector.

[flush]: #flush-timing
[volume]: #keeping-span-volume-in-check
[privacy]: configuration.md#what-leaves-your-application
[export]: #choosing-an-exporter
[metrics]: metrics.md#when-measurements-are-exported
[budget]: 4.3.md#bound-trace-volume
[totals]: index.md#read-a-trace
[diagnostics]: 4.3.md#authorized-request-diagnostics
[report]: production-test-results.md#worker-measurements
[outage]: configuration.md#when-the-collector-is-down
[bench]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/README.md#persistent-workers-and-exporter-benchmarks
[results]: 4.3.md#worker-and-exporter-measurements
