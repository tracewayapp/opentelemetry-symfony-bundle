# End-to-end harness

Boots a real Symfony kernel with this bundle installed via a path repository, exports over a real OTLP `http/json` pipeline to a real `opentelemetry-collector`, and asserts on the spans the collector actually received — the failure class unit tests with mocks cannot catch.

```bash
bash e2e/run.sh
```

Requires Docker (Compose v2) and PHP >= 8.1 with Composer. Runs in CI via `.github/workflows/e2e.yml`.

What it asserts: SERVER span named `GET /hello/{name}` with `http.route`, status code, method, `network.peer.address`, and `service.name`; the manual `TracingInterface` span; the `cache.get` miss span; a Guzzle CLIENT span for a real request answered 404 by the collector, with the real `network.peer.address` and `network.peer.port`; exactly 5 of 22 Doctrine spans under `max_spans_per_trace: 5`, with `traceway.db.spans_dropped = 17` on the controller span (the app runs with `traces.kernel` enabled) and no deprecated `db.statement`; and that all spans share one trace.

## Failures

```bash
bash e2e/failures.sh
```

Needs no Docker. Runs the application where nothing listens for telemetry, against a collector that accepts connections and never answers, and with a malformed `OTEL_RESOURCE_ATTRIBUTES`. The application has to answer each time, within a limit. The collector that never answers is tried three ways: with the SDK alone, with `sdk.outage_protection`, which waits for one attempt, and from a second process, which does not wait at all.

## Conformance

```bash
bash e2e/conformance/run.sh
```

The scenario exercises the HTTP, console, scheduler, Messenger, Mailer, cache, Twig, DBAL and logging integrations. [Weaver](https://github.com/open-telemetry/weaver) compares exported telemetry to the released semantic conventions. The checker accepts known application and bundle attributes. Deprecated messaging keys fail this check. AI conventions have their own registry. Set `SEMCONV_VERSION` to check against another release.

## Extending

To extend, add scenario steps in `scenario.php` and matching checks in `assert.php` — the collector's raw output lands in `output/traces.jsonl` for inspection.

## Persistent workers and exporter benchmarks

Use Docker Compose v2, Python 3, Composer and PHP 8.5. The worker fixture reuses the conformance kernel. The test starts two workers, sends concurrent requests to loopback port 28470 (override with `WORKER_PORT`), checks the Collector output and removes its containers and output directory on exit.

```bash
PROTOCOL=http/json REQUESTS=2000 bash e2e/worker/run.sh
PROTOCOL=http/protobuf REQUESTS=2000 bash e2e/worker/run.sh
composer -d e2e install
php e2e/worker/benchmark.php
```

CI checks JSON and Protobuf, a one-second p95 worker ceiling and a 250 ms p95 exporter ceiling per 20-span batch. These broad checks catch severe regressions. See [4.3 measurements](../docs/4.3.md#worker-and-exporter-measurements) for local timings.

## Local Grafana demo

Use the same prerequisites. Stop the worker test before launching the demo. The fixture serves synthetic traffic and exposes test-only worker headers. Keep it on loopback.

```bash
composer -d e2e/conformance install --no-dev --optimize-autoloader
cd e2e/worker
docker compose -f compose.yaml -f demo.yaml up -d
curl http://127.0.0.1:28470/items/42
curl http://127.0.0.1:28470/stream
curl http://127.0.0.1:28470/fail
```

After Grafana is ready, repeat the requests and open [Grafana Explore](http://127.0.0.1:28471/explore). In Tempo search for service `traceway-worker`. The last route intentionally returns HTTP 500. Remove the demo and its temporary volumes from `e2e/worker` when finished.

```bash
docker compose -f compose.yaml -f demo.yaml down -v
```
