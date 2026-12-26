# Performance

Near-zero overhead when the SDK is inactive — every component short-circuits via `isEnabled()`. When tracing is on, almost all cost is in span export, not instrumentation. PHP has no background thread, so the export runs in the process that served the request. The bundle triggers it once the response is sent (`traces.flush`). In a worker runtime that is one export per request: about a tenth of a millisecond of worker time with `ext-protobuf` and a collector nearby, and one to two milliseconds without the extension (see below). Where throughput matters more than who waits, `traces.flush.enabled: false` leaves exporting to the SDK's batches.

A request the sampler left out costs little: below a span that is not recorded, queries, cache reads, templates and kernel events are not built at all. With a sampler of your own (`traces.sampler`), which may decide differently for a child, they are.

Two cases still export while the user waits, because the SDK's batch processor does so from whichever span ends next: a request with more than `OTEL_BSP_MAX_EXPORT_BATCH_SIZE` spans (512), and one still running `OTEL_BSP_SCHEDULE_DELAY` (5 s) after its first span ended. `OTEL_BLRP_SCHEDULE_DELAY` (1 s) does the same for logs. Raise those limits, or cap the spans (see below), if a slow collector shows in your response times. For a collector that does not answer at all, see [When the collector is down](configuration.md#when-the-collector-is-down).

**Install `ext-protobuf` where throughput matters.** The SDK serializes every export through the protobuf library, `http/json` included, and without the extension that library is PHP code. Measured on PHP 8.5 for the spans of one request:

| Spans | Protocol | Without the extension | With `ext-protobuf` |
|---|---|---|---|
| 7 | `http/json` | 990 µs | 36 µs |
| 7 | `http/protobuf` | 1240 µs | 2 µs |
| 20 | `http/json` | 1880 µs | 67 µs |
| 20 | `http/protobuf` | 2420 µs | 3 µs |

That is about 140 µs per span in the process that served the request, ten times what recording the span cost. Without the extension keep `http/json`, the cheaper of the two; with it, switch to `http/protobuf`. `bin/console traceway:doctor` tells which case you are in.

For high-traffic apps:

- Run a local OTel Collector at `localhost:4318` (sub-ms latency) and let it forward asynchronously.
- Enable head sampling: `OTEL_TRACES_SAMPLER=parentbased_traceidratio` + `OTEL_TRACES_SAMPLER_ARG=0.1`.
- Use `traces.excluded_paths` / `traces.cache.excluded_pools` to drop noisy spans.

## Keeping span volume in check

Doctrine spans are usually the bulk of what a Symfony app exports, and two options decide how much they weigh:

- `traces.doctrine.record_statements` puts the SQL on every DB span (`db.query.text`), with its literals masked when set to `sanitized`. It is off by default; a span with it is typically 3 to 5 times the size of one without. `traces.doctrine.max_statement_length` (16384 bytes) cuts the statements that would be megabytes: a bulk `INSERT`, an `IN` list of thousands.
- `traces.doctrine.min_duration_ms` keeps fast statements out of the trace. They are still counted: the request, command or message span carries the number and total duration of all its statements in `traceway.db.query.count` and `traceway.db.query.duration`. `traces.cache.min_duration_ms` does the same for cache operations, with `traceway.cache.hits` and `traceway.cache.misses`.
- `traces.doctrine.max_spans_per_trace` caps the DB spans one trace may carry. A handler that runs thousands of single-row statements in a loop otherwise produces one span each; past the cap the statements still run, untraced, and the parent span reports how many were skipped in `traceway.db.spans_dropped` (the controller span rather than the request span when `traces.kernel` is enabled).

`traces.kernel` (off by default) adds five or six INTERNAL spans to every traced request: one per kernel event and one for the controller. The decorated event dispatcher costs about 1 µs per kernel event when it creates no span (SDK inactive, or no request span), and about 9 µs per span it creates, before export. Enable it where you investigate request latency, or combine it with sampling.

A whole message type can be taken out of tracing with `traces.messenger.excluded_messages`. Combined with `doctrine.only_with_parent` (the default) its handler's queries have no parent and are not traced either.

Metrics under PHP-FPM deserve the same care: every request is a process, so every request exports a complete set of histograms, and the SDK's `process` resource detector stamps `process.pid` on each export. A backend then sees one series per worker that can never aggregate. Either leave `metrics.doctrine` off under FPM, or set `OTEL_PHP_DETECTORS` to a list without `process` (for example `env,host,os,sdk,sdk_provided`) so all workers of a host share one identity.
