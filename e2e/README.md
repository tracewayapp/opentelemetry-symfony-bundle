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

Makes the bundle emit everything it has, a scheduled task included, except AI telemetry, whose conventions are a registry of their own, and has [Weaver](https://github.com/open-telemetry/weaver), OpenTelemetry's own checker, compare it with a release of the semantic conventions. `check.php` fails on every violation it does not explain: attributes of Symfony that no convention covers, and `messaging.system`, which is emitted next to its successor. Set `SEMCONV_VERSION` to check against another release.

## Extending

To extend, add scenario steps in `scenario.php` and matching checks in `assert.php` — the collector's raw output lands in `output/traces.jsonl` for inspection.
