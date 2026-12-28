# Reliability and Standards Test Results

**December 26, 2026** · Revisions `54f1079` and `8ad39ee`, plus the fixes
listed below.

We built a temporary Symfony 8.2.2 bookshop that enables every integration
except Symfony AI and answers 40 fault-injection requests. The same
application without the bundle served as the control. The bundle changed
no response and memory stayed flat in every long run. The run found two
defects. Both are fixed and have regression tests. Traced code inside a
PHP Fiber required extra configuration in this run. See the
[4.4.0 follow-up](4.4.md) for later fixes and their verification.

The repository changed while the tests ran. `8ad39ee` was later replaced by
`993e7bd`, which differs in runtime code only in the configuration class.
The working tree after `993e7bd`, including other unreleased work and the
fixes, passed its full suite of 1,485 tests and PHPStan level 10.

## Defects Found and Fixed

| Defect | Effect before the fix |
| --- | --- |
| `sdk.resource_attributes` and `sdk.exporter_otlp_headers` were ignored when the process environment already defined the variable. | A container that sets `OTEL_RESOURCE_ATTRIBUTES` lost `service.version` and every other configured attribute without a message. A configured `Authorization` header would be lost the same way. |
| Invalid UTF-8 in an attribute key passed to `TracingInterface::trace()` or returned by a span attribute provider. | The OTLP exporter dropped the **whole batch**. The request's logs still arrived and referred to spans that were never exported. |

The SDK reads `getenv()` before `$_SERVER`, and the bundle wrote only to
`$_SERVER` and `$_ENV`. On non-threaded PHP builds the bundle now updates
the process environment too. Threaded builds log a warning that names the
variable, as described under [SDK settings][sdk].

Attribute keys and string values from both entry points are now scrubbed.
Empty keys are skipped because OpenTelemetry forbids them. A key set
directly through the OpenTelemetry API still reaches the exporter unchanged.

## Fiber Behavior in the Original Run

A query or `trace()` call inside a Fiber raised a warning from the
OpenTelemetry context library. In Symfony's debug mode the request then
returned HTTP 500. With debugging off it returned 200 and logged the
warning. The control returned 200 in both modes.

Enabling `OTEL_PHP_FIBERS_ENABLED` with the FFI extension removed the
failure on the non-threaded build. Activating the parent context inside
the Fiber removed it everywhere and kept the spans under the controller.
The [deployment guide][fibers] now describes both options. For applications using 4.4.0, `FiberContext::wrap()` activates the captured
parent and detaches it when the callable finishes.

## Setup

| Component | Version or setting |
| --- | --- |
| Symfony | 8.2.2, the [latest stable release][releases]: FrameworkBundle, Messenger, Scheduler, Mailer, HttpClient, SecurityBundle, Lock, TwigBundle, MonologBundle 4.1.0 |
| Data | DBAL 4.6.0, ORM 3.8.0, PostgreSQL 17, Redis 7 through Predis 3.8 |
| OpenTelemetry | API 1.14.0, SDK 1.21.0, OTLP exporter 1.8.0, semantic conventions 1.46.0, Collector Contrib 0.167.0, Weaver 0.30.0 |
| Local runtime | PHP 8.5.6 CLI and built-in web server, macOS arm64, pure PHP Protobuf |
| Worker runtime | FrankenPHP with PHP 8.5.14 (threaded) in Docker, four workers, OPcache preloading, tracing JIT, `ext-protobuf` 5.37.0 |

`composer create-project symfony/skeleton:"8.2.*"` created the application.
Composer installed the bundle from a local path repository and Symfony Flex
registered it from the community recipe. Three environments shared all
other configuration: every option enabled, the recipe defaults and the
control without the bundle.

## Standards

### Symfony

| Check | Result |
| --- | --- |
| Production container | `cache:clear` with debugging off logged no deprecation. `lint:container` passed. |
| [Performance checklist][perf] | A single-file container, OPcache, preloading and JIT ran without warnings. PHP preloaded 1,377 classes, 56 of them from the bundle. |
| [Coding standards][standards] | PHP CS Fixer with the Symfony rule sets found nothing to change in 338 files. PHPStan level 10 reported no errors. |
| [Bundle best practices][bundles] | Directory layout, explicit prefixed services, `docs/index.md`, the `symfony-bundle` type and the CI matrix with lowest dependencies follow the guide. |
| 4.4 commands | `traceway:doctor --production` reported 14 passing checks and two warnings, for the missing `ext-protobuf` and inactive outage protection. `traceway:test-export` was acknowledged by the Collector. |

Three points differ from the guides.

- The bundle class and the `open_telemetry` key have no vendor prefix.
  Renaming them would break existing configuration.
- `symfony/deprecation-contracts` and `composer-runtime-api` are used but
  arrive only through other packages.
- Two exception messages about the AWS package don't end with a period.

### OpenTelemetry

Weaver compared 1,714 spans, 24 span events, 421 logs and 241 metric data
points with [semantic conventions 1.46.0][semconv], the current version.
It reported no violation in the HTTP, database, messaging or CLI
attributes. The remaining findings name attributes outside the registry:
the [bundle's own][own], Symfony's log context keys and the test
application's.

A second check read everything the Collector received. It covered 915,797
spans from the concurrent run.

| Rule | Result |
| --- | --- |
| Instrumentation scope | Every span carries the scope name, version and schema URL. |
| Parentage | Every parent was exported in the same trace. Under six concurrent clients, each of the 37,787 requests without an incoming parent started its own trace. |
| [HTTP status][http] | Server spans stay unset for 4xx and are errors from 500. Client spans are errors from 400. |
| [Errors][errors] | `error.type` appears only together with the error status. No span sets the status to `OK`. |
| Secrets | Planted tokens, passwords, an API key option and a masked email field appeared nowhere in the output. |
| [Exception signal][exceptions] | `OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN` moved 15 exception events to log records with `logs` and kept both with `logs/dup`. |

## Same Behavior with and without the Bundle

| Runtime | Requests compared | Result |
| --- | ---: | --- |
| One reused kernel | 61 | 57 identical. Four differ by design: a new order ID, a cache entry left by the previous run, the injected `traceparent` and the bundle's own Twig functions. |
| PHP built-in web server | 9 | Identical status and body, including `exit()`, memory exhaustion and a time limit. |
| FrankenPHP workers | 8 | Identical status and size, and three worker restarts in both. |

## Crash Resistance

Every row returned the status of the control and left no scope active.

| Fault | What the bundle did |
| --- | --- |
| Uncaught exceptions and errors, HTTP 418 and 503, SQL errors, a failing response listener, a failing subrequest | Closed every span with the status the conventions require. |
| A leaked scope, an ended current span, a foreign scope detached, a 2 MB attribute, 3,000 attributes, 200 nested spans | Cleaned up before the next request. The leaked scope stayed active in the control. |
| 1,000 spans and 150 queries in one request | Kept 400 spans and 100 database spans and reported the dropped counts. |
| A sampling voter, attribute provider or name resolver that throws | Kept the request and counted `voter.failure` and `customization.failure` in the health metric. |
| Upstream 404 and 500, redirects, a 512 KiB body, an unread response, a timeout, a refused connection, a DNS failure, five concurrent calls, a cancelled call | Recorded one client span per call. Cancelled calls carry no error. |
| `exit()`, memory exhaustion, a time limit, a stream or terminate listener that throws | Delivered the request span at shutdown. Under FrankenPHP the worker restarted, as it did in the control. |
| A Collector that is down, silent or recovering | All seven scenarios of the [failure script][failures] passed. |

Console commands kept their exit codes 0, 1, 2 and 3. One worker consumed
retries, rejected batch items and unrecoverable messages and moved the
latter to the failure transport.

## Memory

Live bytes are [PHP memory in use][memory] after cycle collection.

| Workload | Operations | With the bundle | Control |
| --- | ---: | --- | --- |
| One reused kernel, all routes, `54f1079` | 21,840 | 36,231,792 to 36,237,904 live bytes over the last 13,104 requests. RSS 83.9 MiB throughout. | Not comparable. The leaked-scope route grows without the bundle's cleanup. |
| One reused kernel, all routes, `8ad39ee` | 13,900 | 37,648,232 to 37,660,304 live bytes over the last 6,953 requests. RSS 85.8 MiB throughout. | |
| FrankenPHP, six clients, `54f1079` | 60,000 | RSS 245.5 to 249.9 MiB | |
| FrankenPHP, six clients, `8ad39ee` with the fixes | 40,000 | RSS 245.8 to 249.6 MiB, no worker restart | |
| Messenger worker, three message types | 15,000 | 27.3 to 27.2 MB live after the last class was loaded | 15.7 MB, constant |

Both kernel runs grew once by about 190 KB near the first periodic metric
export. Symfony restarts a FrankenPHP worker after 500 requests by default.
We set `FRANKENPHP_LOOP_MAX=0` so that a leak could not hide behind a
restart.

## Overhead

One reused kernel served `/books/{id}`, which runs one query and renders
two templates. Values are medians in microseconds over 3,000 requests on
the local runtime with PostgreSQL on loopback. Export happens after the
response.

| Configuration | Handling | After the response |
| --- | ---: | ---: |
| Without the bundle | 334 | 1 |
| `OTEL_SDK_DISABLED=true` | 318 | 2 |
| Defaults, not sampled | 329 | 3 |
| Defaults, recording, no exporter | 349 | 4 |
| Defaults, exporting | 601 | 2,515 |
| Every option, no exporter | 615 | 20 |
| Every option, exporting | 853 | 4,806 |

Differences below 20 µs are within the noise of this setup. Serializing
in PHP dominates the export. The doctor warns when `ext-protobuf` is
missing.

Under FrankenPHP with the extension, the fault mix ran at 1,306 requests
per second with a median of 3.3 ms and a 99th percentile of 21.6 ms.
A sampling profile of the same build, with every option enabled and no
exporter, attributed 11.7% of the request time to bundle code and 31.6%
to the SDK. No function of the bundle exceeded 1%.

## Follow-up in 4.4.0

- The bundle recognizes the older Flex recipe's literal `%project_name%`
  in Dotenv. Set the deployment service name explicitly.
- Diagnostic commands no longer start a console span of their own.
- A stream failure before headers are committed now updates the HTTP
  status on the span and duration metric. A direct `exit()` can still
  leave the status unknown when Symfony never produces a response.
- The [conformance checker][checker] exercises retries and the bundle's
  own metrics. Messaging counters use `messaging.operation.name`.
- Release archives omit the coding standards and Codecov configuration.

## Limits of This Run

Symfony AI, gRPC export, Pyroscope profiling, request diagnostics, AWS
X-Ray, PHP-FPM, DBAL 3, PHP 8.6 and brokers other than the Doctrine
transport were outside this run. The earlier reports cover several of
them. Test coverage was not measured. These are local measurements on one
machine over minutes.

The application, its drivers, containers and raw telemetry were removed.
The regression tests remain in `tests/Util/Utf8Test.php` and
`tests/OpenTelemetryBundleTest.php`. Run the [repository checks][tests]
to repeat the standard gates.

[sdk]: configuration.md#sdk-settings
[fibers]: ../DEPLOYMENT.md#code-that-runs-in-fibers
[releases]: https://symfony.com/releases
[perf]: https://symfony.com/doc/current/performance.html
[standards]: https://symfony.com/doc/current/contributing/code/standards.html
[bundles]: https://symfony.com/doc/current/bundles/best_practices.html
[semconv]: https://opentelemetry.io/docs/specs/semconv/
[own]: semantic-conventions.md#bundle-specific-attributes
[http]: https://opentelemetry.io/docs/specs/semconv/http/http-spans/
[errors]: https://opentelemetry.io/docs/specs/semconv/general/recording-errors/
[exceptions]: https://opentelemetry.io/docs/specs/semconv/exceptions/exceptions-spans/
[failures]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/failures.php
[memory]: https://www.php.net/manual/en/function.memory-get-usage.php
[checker]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/conformance/check.php
[tests]: production-test-results.md#repeating-the-checks
