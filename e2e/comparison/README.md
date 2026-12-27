# Compare Symfony Request Instrumentation

This optional benchmark runs the same small Symfony controller in isolated
Composer projects. Run it on an idle host with Bash and Docker.

```console
$ bash e2e/comparison/run.sh
$ SCENARIO=controller bash e2e/comparison/run.sh
$ SCENARIO=suite WITH_AUTO=0 REQUESTS=5000 ROUNDS=6 FORMAT=json bash e2e/comparison/run.sh > comparison.json
$ python3 e2e/comparison/summary.py comparison.json
```

The image build downloads PHP extensions and Composer packages. The
measurement container has no network, one CPU, 384 MiB of memory and a
four-minute deadline per scenario. The runner removes its container and
temporary image tag on exit. Docker may retain build layers.

## What Each Project Runs

| Project | HTTP tracing |
| --- | --- |
| `baseline` | Symfony without HTTP instrumentation |
| `traceway` | The checkout mounted through a Composer path repository, using the tracing options for each scenario |
| `worldia` | [Worldia 3.15][worldia] with tracing enabled and metrics and logging disabled |
| `official` | [OpenTelemetry Symfony auto-instrumentation][official] with the native OpenTelemetry extension |

The default image includes `ext-opentelemetry` for every project. Only the
official project loads the automatic Symfony hooks. It participates in
`request` and `unsampled`. Use
`WITH_AUTO=0 bash e2e/comparison/run.sh` to compare the two bundles and
the baseline without the extension.

The fixture checks that PHP, Symfony, OpenTelemetry API and SDK versions
match. It reports the actual versions because dependency updates can
change performance. All projects in a scenario use the same sampler, empty
resource, W3C Trace Context propagator and synchronous in-memory span
exporter. Worldia receives the shared provider through its Symfony service.
There is no Collector, serialization or network export.

## Choose a Scenario

`SCENARIO=suite` builds the image once and runs the five scenarios below
in separate containers. Omit `SCENARIO` to run just `request`.

| Scenario | Work per request | Traceway spans | Worldia spans |
| --- | --- | ---: | ---: |
| `request` | Default HTTP tracing for each bundle | 1 | 2 |
| `unsampled` | The same route with the SDK's always-off sampler | 0 | 0 |
| `controller` | HTTP server and controller | 2 | 2 |
| `cache` | Controller and 20 reads from an array cache | 22 | 22 |
| `cache-filtered` | The same reads with a 1,000 ms threshold and misses retained | 3 | 3 |

The other four scenarios use the always-on sampler. Each cache request
starts with an empty pool. The first read populates it and the next 19
reads hit it. The baseline performs the same application work in each case.

## Read the Results

The defaults are 2,000 measured requests per project and four rounds.
`REQUESTS` accepts 1 to 20,000. `ROUNDS` accepts 1 to 12. Each round starts
a fresh PHP CLI process per project. The runner rotates project order.
Each process boots a production kernel with debug disabled and performs
100 warm-up requests.

The timer covers request creation, handling and kernel termination for
`GET /items/42`. After each request the fixture checks the HTTP 200
response and body, verifies that no span remains active and empties the
exporter. For sampled requests it checks the server span, the expected
controller and cache parents, trace IDs and hit and miss counts where
applicable. The baseline and unsampled runs must export no spans. These
checks run outside the timer.

The table shows the median of the round averages, the total number of
measured spans and the names emitted per request. JSON includes individual
round averages and PHP heap changes after cycle collection. A small
positive heap change alone cannot establish a leak.

Review span coverage alongside the timings. For example, Worldia can emit
a controller span as well as a server span. The fixture leaves those
differences visible. Results describe this route on the measured host.
They exclude network I/O, databases, exporters beyond in-memory capture,
and PHP-FPM process startup.

## Recorded Runs

See the [4.5 measurements](../../docs/4.5.md#measurements) and
[raw samples](4.5-results.json) for the complete suite. CI runs six rounds
of 2,000 requests. The summary script checks all five scenarios and fails
if the median Traceway heap increase exceeds 64 KiB in any one of them.
Timing differences between bundles are informational.

The [earlier request comparison](sample-results.json) used four rounds of
5,000 requests with the 4.4 development checkout on an ARM64 Docker host.
All 80,000 measured requests returned HTTP 200 with the expected body.

| Project | Median round average, µs per request | Spans per request |
| --- | ---: | --- |
| Symfony baseline | 24.07 | None |
| Traceway checkout | 61.11 | `GET /items/{id}` |
| Worldia 3.15.0 | 70.78 | `GET /items/{id}`, `sf.controller.main` |
| Official auto-symfony 1.7.3 | 54.88 | `GET item` |

The first round was slower across all four projects. Check the individual
samples before drawing conclusions about a small timing difference.

[worldia]: https://github.com/worldia/instrumentation-bundle/tree/3.15.0
[official]: https://github.com/opentelemetry-php/contrib-auto-symfony
