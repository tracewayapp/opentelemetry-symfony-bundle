# Compare Symfony Request Instrumentation

This optional benchmark runs the same small Symfony controller in isolated
Composer projects. Run it on an idle host with Bash and Docker.

```console
$ bash e2e/comparison/run.sh
$ REQUESTS=5000 ROUNDS=4 FORMAT=json bash e2e/comparison/run.sh > comparison.json
```

The image build downloads PHP extensions and Composer packages. The
measurement container has no network, one CPU, 384 MiB of memory and a
four-minute deadline. The runner removes its container and temporary image
tag on exit. Docker may retain build layers.

## What Each Project Runs

| Project | HTTP tracing |
| --- | --- |
| `baseline` | Symfony without HTTP instrumentation |
| `traceway` | The checkout mounted through a Composer path repository, using default request tracing |
| `worldia` | [Worldia 3.15][worldia] with tracing enabled and metrics and logging disabled |
| `official` | [OpenTelemetry Symfony auto-instrumentation][official] with the native OpenTelemetry extension |

The default image includes `ext-opentelemetry` for every project. Only the
official project loads the automatic Symfony hooks. Use
`WITH_AUTO=0 bash e2e/comparison/run.sh` to compare the two bundles and
the baseline without the extension.

The fixture checks that PHP, Symfony, OpenTelemetry API and SDK versions
match. It reports the actual versions because dependency updates can
change performance. All projects use the same always-on sampler, empty
resource, W3C Trace Context propagator and synchronous in-memory span
exporter. Worldia receives the shared provider through its Symfony service.
There is no Collector, serialization or network export.

## Read the Results

The defaults are 2,000 measured requests per project and four rounds.
`REQUESTS` accepts 1 to 20,000. `ROUNDS` accepts 1 to 12. Each round starts
a fresh PHP CLI process per project. The runner rotates project order.
Each process boots a production kernel with debug disabled and performs
100 warm-up requests.

The timer covers request creation, handling and kernel termination for
`GET /items/42`. After each request the fixture checks the HTTP 200
response and body, verifies that no span remains active and empties the
exporter. It requires one server span per instrumented request and zero
spans for the baseline. These checks run outside the timer.

The table shows the median of the round averages, the total number of
measured spans and the names emitted per request. JSON includes individual
round averages and PHP heap changes after cycle collection. A small
positive heap change alone cannot establish a leak.

Review span coverage alongside the timings. For example, Worldia can emit
a controller span as well as a server span. The fixture leaves those
differences visible. Results describe this route on the measured host.
They exclude network I/O, databases, exporters beyond in-memory capture,
and PHP-FPM process startup.

## Example Run

The [recorded JSON](sample-results.json) comes from the second command
above using Docker on an ARM64 host with the 4.4 development checkout.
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
