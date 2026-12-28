# End-to-End Tests and Local Demo

Use the local demo to explore traces in Grafana. To verify a change, choose
a test from the table below. Each Symfony fixture loads the bundle from
your checkout through a Composer path repository.

Run the commands from the repository root unless a step changes directories.
Use a Git checkout because release archives exclude `e2e/`.

| Goal | Command | Requirements |
| --- | --- | --- |
| [Inspect a trace in Grafana][demo] | Follow the setup below | Docker Compose v2 and Composer |
| [Check what the Collector receives][collector] | `bash e2e/run.sh` | Docker Compose v2 |
| [Test native OTLP/gRPC](../docs/grpc.md) | `bash e2e/grpc/run.sh` | Docker |
| [Verify Grafana queries and alert rules](../docs/monitoring.md) | `python3 examples/monitoring/tests/check.py` | Docker, Python 3 and the dependencies in the guide |
| [Exercise failure handling][failures] | `bash e2e/failures.sh` | Local PHP with loopback access |
| [Check native Redis Cluster tracing](../docs/integrations.md#verify-redis-tracing) | `bash e2e/redis-cluster/run.sh` | Docker, cURL and the bundle's development dependencies |
| [Check semantic conventions][weaver] | `bash e2e/conformance/run.sh` | Docker, cURL and access to the registry |
| [Exercise persistent workers][workers] | `bash e2e/worker/run.sh` | Docker Compose v2 and Python 3 |
| [Compare request tracing in isolated Symfony projects](comparison/README.md) | `bash e2e/comparison/run.sh` | Docker |
| [Measure exporter overhead][workers] | `php e2e/worker/benchmark.php` | Dependencies in `e2e/vendor/` |

Use PHP 8.5 with Composer and PDO SQLite for the full set of examples.
The basic fixture supports PHP 8.1 or later. The conformance fixture
requires PHP 8.2 or later. Composer selects compatible Symfony packages.

## Local Grafana Demo

The demo runs two FrankenPHP workers and a Grafana stack. It exposes
test-only worker headers. Keep the published ports on loopback and stop
any worker test using port 28470 first.

### Start the Services

```console
$ composer -d e2e/conformance install --no-dev --optimize-autoloader
$ cd e2e/worker
$ docker compose -f compose.yaml -f demo.yaml up -d
```

Wait until [Grafana Explore][explore] opens. The first startup can take
longer while Docker downloads the images.

### Generate a Trace

```console
$ curl -i http://127.0.0.1:28470/items/42
$ curl -i http://127.0.0.1:28470/stream
$ curl -i http://127.0.0.1:28470/fail
```

The first two requests return HTTP 200. The last intentionally returns 500.
In Grafana Explore, select **Tempo** and search for the service
`traceway-worker`. Open `GET /items/{id}` to inspect the query, Twig and
Messenger spans. If the list is empty, repeat the requests after the
receiver starts and check the time range.

### Stop the Demo

From `e2e/worker/`, remove the demo containers and their temporary volumes.
Return to the repository root before running the tests below.

```console
$ docker compose -f compose.yaml -f demo.yaml down -v
$ cd ../..
```

## Collector Test

```console
$ bash e2e/run.sh
```

The test uses port 4318 and replaces `e2e/output/traces.jsonl`. It boots
Symfony, sends all three signals to a local Collector and reads the
exported records. Look for `E2E PASSED.` at the end.

The assertions cover the following behavior.

- The `GET /hello/{name}` server span contains the route, method, response
  status and network peer. The resource identifies `e2e-app`.
- The trace includes a manual span, a cache miss and a Guzzle request that
  receives a 404 from the local receiver.
- Five of 22 database operations produce spans. The controller span reports
  `traceway.db.spans_dropped=17`. No span uses `db.statement`.
- All spans for the HTTP request belong to the same trace.
- The CLI runs the setup preview, offline doctor, debug and benchmark
  commands and an export dry run without emitting telemetry.
- Two calls to `traceway:test-export --signal=all` send one span, gauge
  and log each, over JSON and Protobuf. The trace IDs match the CLI
  output. Each log and gauge exemplar links to the corresponding span.

## Failures

```console
$ bash e2e/failures.sh
```

This script runs without Docker. It checks a refused connection, a receiver
that never replies and malformed resource attributes. The silent receiver
is tested with the SDK alone, on the first protected export and from a
second process during the cooldown. Each application process must exit
successfully within its time limit.

## Conformance

```console
$ bash e2e/conformance/run.sh
```

The script uses [OpenTelemetry Weaver][tool] to compare traces, metrics
and logs with the released semantic conventions. It starts a temporary
container and uses local ports 28318, 28320 and 28431. Run one copy at a time.

Inspect `e2e/conformance/output/report.json` for the raw report.
[The checker][check] fails on missing expected spans or metrics and on
unexplained violations. It allows known custom attributes. The separate
GenAI registry and Pyroscope profiles are outside this check.

To try another registry version, set `SEMCONV_VERSION` to its release tag.

```console
$ SEMCONV_VERSION=v1.46.0 bash e2e/conformance/run.sh
```

## Persistent Workers and Exporter Benchmarks

Run the protocols one at a time. Set `WORKER_PORT` if port 28470 is busy.

```console
$ PROTOCOL=http/json REQUESTS=2000 bash e2e/worker/run.sh
$ PROTOCOL=http/protobuf REQUESTS=2000 bash e2e/worker/run.sh
```

Six clients send concurrent requests to two persistent workers. The test
checks responses, trace parentage, diagnostic isolation, redaction, span
limits and the health counter. It reports latency percentiles and sampled
PHP memory per worker, then removes the containers and temporary output.

By default each request opens a new connection. For a longer run, let each
client reuse its connection. This reduces pressure on local TCP ports.

```console
$ KEEP_ALIVE=1 PROTOCOL=http/json REQUESTS=10000 bash e2e/worker/run.sh
$ KEEP_ALIVE=1 PROTOCOL=http/protobuf REQUESTS=10000 bash e2e/worker/run.sh
```

To exercise a mix of sampled and unsampled requests at a steady rate,
let PHP collect cycles on its normal schedule.

```console
$ REQUESTS=100000 KEEP_ALIVE=1 PROTOCOL=http/protobuf TARGET_RPS=400 SAMPLED_PERCENT=10 GC_EVERY=0 bash e2e/worker/run.sh
```

`TARGET_RPS` sets the request rate across all clients. The test fails if
throughput falls below 95% of that rate. Leave it unset to run as fast as
the workers allow. Pick a rate your machine can sustain.

`SAMPLED_PERCENT` sets the probability of a sampled incoming trace, from
1 to 100. The first two requests always carry the sampled flag so the test
can compare authorized and denied diagnostics. A fixed seed makes the rest
reproducible. The test checks that the Collector receives exactly one server
span per sampled request and no spans for unsampled requests.

By default, each worker collects cycles after every request. Set `GC_EVERY`
to a positive interval to collect less often or to zero for PHP's automatic
collection. Each response reports the previous request's live PHP memory.
The test also samples the shared process's resident set size (RSS) from
`/proc/self/status` every 128 requests per worker.

For a separate measurement of SDK conversion and serialization, run the
exporter benchmark with its in-memory transport.

```console
$ composer -d e2e install
$ php e2e/worker/benchmark.php
```

The [CI workflow][ci] checks both protocols. The worker test requires p95
below one second. The exporter benchmark allows up to 250 ms at p95 for a
20-span batch. These thresholds catch large regressions. Use the
[4.3 measurements][measurements] as an example of how to report local results.

## Checking a Rolling Upgrade and Runtime Cost

From the project root, install the development dependencies and use a
trusted checkout of the release you are upgrading from.

```console
$ composer install
$ php -d opcache.enable_cli=1 e2e/performance/reuse.php
$ python3 e2e/performance/check.py /path/to/4.2.1
$ REQUESTS=100000 KEEP_ALIVE=1 PROTOCOL=http/protobuf bash e2e/worker/run.sh
```

The reuse test alternates between sampled and dropped requests 100,000
times with automatic cycle collection off. It shares a prepared SQLite
statement, a cache and a Twig extension across requests. Each iteration
checks the result, span parents, trace IDs, query masking, cache and query
totals, and release of the root span and context. After warmup, live PHP
memory must stay within 512 KiB of its first measurement.

The comparison uses the same dependencies for both versions. It serializes
a Messenger envelope with the older code and checks its parent and trace
IDs with the current code. It then compares five rounds of DBAL, Cache
and Twig operations with a 25% median regression limit. The workload
requires SQLite. Pull requests also compare against the base commit with
`--max-regression 15`. A separate process checks that 255 distinct queries
of about 8 KiB each grow the SQL summary cache by less than 512 KiB. It
also runs 100,000 requests through a shared Doctrine span limit with PHP
cycle collection disabled. Every 25,000 requests it checks for retained
spans and measures live PHP memory.

Use a 4.4 or later checkout for the more detailed comparisons. Run them
on an idle host. The DBAL test times 30 executions of one prepared SQLite
statement with SQL masking and query diagnostics enabled. It checks the
results, spans, sanitized text and repeat count. CI compares it with
`v4.4.0` and allows a 15% median regression.

```console
$ python3 e2e/performance/check.py /path/to/4.4.0 --dbal --max-regression 15
$ python3 e2e/performance/check.py /path/to/4.4.0 --cache
```

The `--cache` comparison runs six alternating rounds per threshold, first 0 ms
and then 1 ms. Both runs keep misses, redact keys and check the query
and cache totals on the main span. The reported times cover 20 cache reads,
50 Twig renders and the full workload, including 30 database queries.

The [HTTP comparison](comparison/README.md) measures Symfony, Traceway
and Worldia with isolated Composer installations. It checks span counts,
parent relationships and worker heap growth in five scenarios.

The long worker test checks live PHP memory between requests. Each
worker's median over the last 500 requests must stay within 1 MiB of the
median over the 500 requests before its midpoint. The process RSS limit
allows 32 MiB of growth between the midpoint and final windows. GitHub
Actions runs this check weekly and on manual E2E runs, followed by 30,000
requests at 150 requests per second with 10% sampling and automatic garbage
collection. Pull requests use the shorter worker test with both wire formats.

The worker sends an allowed baggage value on alternate requests and a
second key that the application must reject. It checks the value against
the request ID and verifies that each sampled item request sees one
repeated query pattern with exactly two executions.

For a longer run, select `million_requests` when starting the E2E workflow
manually, or run the following command locally.

```console
$ REQUESTS=1000000 SAMPLED_PERCENT=1 GC_EVERY=0 KEEP_ALIVE=1 PROTOCOL=http/protobuf bash e2e/worker/run.sh
```

To run for a full day, use a dedicated host that stays awake. This command
paces the requests, leaves PHP's automatic cycle collection enabled and
exports metrics every 30 seconds to limit disk usage.

```console
$ REQUESTS=1036812 TARGET_RPS=12 SAMPLED_PERCENT=1 GC_EVERY=0 KEEP_ALIVE=1 WORKER_METRIC_INTERVAL_MS=30000 PROTOCOL=http/protobuf bash e2e/worker/run.sh
```

The script prints an hourly memory sample. Allow additional time for startup,
export verification and teardown.

## Extending the Tests

Add a behavior to [the scenario][scenario] and its expected output to
[the assertions][assertions]. For a new convention, extend the conformance
scenario and check the raw report before changing the list of permitted
custom attributes.

[demo]: #local-grafana-demo
[collector]: #collector-test
[failures]: #failures
[weaver]: #conformance
[workers]: #persistent-workers-and-exporter-benchmarks
[explore]: http://127.0.0.1:28471/explore
[tool]: https://github.com/open-telemetry/weaver
[check]: conformance/check.php
[ci]: ../.github/workflows/e2e.yml
[measurements]: ../docs/4.3.md#worker-and-exporter-measurements
[scenario]: scenario.php
[assertions]: assert.php
