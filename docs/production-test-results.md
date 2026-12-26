# Symfony 8.2 production test results

26 December 2026 · Bundle revision `714523e` plus the HTTP header fix described below

**The tested configuration passed after one fix.** Across 50,000 measured HTTP requests and 20,000 Messenger deliveries, there were no unexpected application failures, open scopes between operations or signs of sustained PHP heap growth. The tests also covered collector outages and a deliberate fatal error. These results apply to the workloads below. They cannot guarantee indefinite uptime or certify every OpenTelemetry convention.

The [4.3 verification report](4.3.md#verification) covers the subsequent changes to default query redaction and messaging conventions, plus the new worker and profiling checks.

## Deployment choices

- **Keep trace flushing enabled for predictable worker times.** With kernel detail off and OTLP/HTTP JSON, disabling the termination flush cut mean time from 3.061 to 1.449 ms but raised p99 from 5.909 to 97.972 ms. The SDK can flush a batch while serving a later request. Use sampling to control volume and measure the tail before changing the flush policy.
- **Give each long-lived worker its own identity when exporting cumulative metrics.** The first `traceway:doctor` run warned about a missing `service.instance.id`. With `OTEL_PHP_DETECTORS=env,host,os,process,service_instance`, the Collector saw distinct IDs for the command and worker. Doctor reported 12 OK, zero warnings, zero errors, two skipped and three informational checks. Preserve any other detectors your deployment needs. See [service identity](https://opentelemetry.io/docs/specs/semconv/resource/service/) and the [single-writer rule](https://opentelemetry.io/docs/specs/otel/metrics/data-model/#single-writer).
- **Configure application-specific query redaction.** The stock scenario redacted `sig` but exported the synthetic value of `token`. Adding `open_telemetry.traces.redacted_query_parameters: [token, access_token, api_key]` masked `token` on both inbound and outbound spans. The original markers were absent from the final Collector output. Review your own parameter names against the [URL conventions](https://opentelemetry.io/docs/specs/semconv/url/).
- **Use DBAL 4.3 or newer with HttpFoundation 8.2.2.** Its Composer metadata conflicts with older DBAL releases. The main run used DBAL 4.6.0.

## Setup and quality checks

[Symfony's release list](https://symfony.com/releases) and Composer identified 8.2.2 as the latest stable version on the test date. The disposable shop application used FrameworkBundle, HttpKernel and HttpFoundation 8.2.2, [PHP 8.5](https://www.php.net/supported-versions.php) CLI 8.5.6 on macOS arm64, OPcache, SQLite, OpenTelemetry API 1.14.0, SDK 1.21.0, OTLP exporter 1.8.0 and semantic conventions 1.46.0. Neither ext-protobuf nor ext-opentelemetry was loaded.

The app extended a copy of the [conformance scenario](../e2e/conformance/scenario.php) with item and memory exhaustion routes, a front controller and worker drivers. Composer installed the local bundle through a path repository with [optimized autoloading and no dev packages](https://symfony.com/doc/current/deployment.html). Debug was off. Cache clear with warm-up, container lint, platform checks and strict Composer validation passed. Composer reported no known production dependency advisories at test time.

| Check | Result |
|---|---|
| PHPUnit 13.5.6, Symfony 8.2.2, DBAL 4.6.0 | 1,342 passed, 28 skipped, 7,507 assertions |
| Separate DBAL 3.10.7 run, FrameworkBundle 8.1.15, HttpFoundation 7.4.27 | 1,323 passed, 47 skipped, 7,430 assertions |
| PHPStan level 10 | Zero errors with the project configuration. The excluded Symfony 8.2 header mapper also passed separately. DBAL 3 adapters were exercised by PHPUnit. |
| [Symfony coding standards](https://symfony.com/doc/current/contributing/code/standards.html) | PHP CS Fixer checked all 288 source and test files without cache. Zero changes required. |

Both suites ran with direct Symfony deprecations, PHP deprecations and notices treated as failures. The main suite skipped 25 DBAL 3 cases and three missing-AWS cases. The second suite skipped 43 DBAL 4 cases, one Symfony 8.2 case and the same three AWS cases.

Removing the AWS dev package also removed the transitive OTLP exporter. That exploratory full run had five failures and one error in tests expecting the installed packages. The two missing-package kernel tests passed. The X-Ray constructor test always skips, so a direct call in the app without AWS separately verified the expected `LogicException`. Restoring the declared dev dependencies produced the passing DBAL 3 result above.

## Worker measurements

Each profile ran in a fresh 64 MiB PHP process with one reused kernel, 200 warm-up requests and 10,000 measured requests. Every ten requests included seven item reads with SQLite, cache, Twig, manual tracing and Messenger dispatch, one streamed response, one unmatched URL and one intentional controller exception. The driver checked response codes, successful bodies and [scope detachment](https://opentelemetry.io/docs/languages/php/instrumentation/) on every iteration.

Times include request construction, handling, buffered content and termination, including synchronous export to a loopback Docker Collector. They measure serial worker occupancy. They exclude network delivery to an end user. Metrics and error log export stayed enabled when the SDK was active.

| Profile | Mean ms | p50 ms | p95 ms | p99 ms | Peak PHP allocation |
|---|---:|---:|---:|---:|---:|
| SDK disabled | 0.081 | 0.080 | 0.101 | 0.111 | 8 MiB |
| Always-off trace sampler, Protobuf | 0.354 | 0.166 | 1.971 | 2.893 | 10 MiB |
| Sampled, kernel detail on, Protobuf, flush | 4.206 | 3.961 | 6.433 | 8.170 | 10 MiB |
| Sampled, kernel detail off, JSON, flush | 3.061 | 2.910 | 4.581 | 5.909 | 18 MiB |
| Sampled, kernel detail off, JSON, SDK batching | 1.449 | 0.215 | 1.424 | 97.972 | 14 MiB |

Only the last two rows isolate flush behavior. The other rows change multiple settings. At 2,500-request intervals after warm-up, [live PHP memory](https://www.php.net/manual/en/function.memory-get-usage.php) after [cycle collection](https://www.php.net/manual/en/function.gc-collect-cycles.php) was identical at all four checkpoints in each of the first four profiles. The sampled Protobuf run held at 6,907,344 bytes. Batched live usage fluctuated between 7.26 and 7.87 MB, with 14 MiB reserved throughout those checkpoints. Weak maps consistently held one request and zero responses. PHP heap measurements do not cover every native allocation.

Two [Messenger workers with service reset](https://symfony.com/doc/current/messenger.html) consumed 10,000 synthetic envelopes each from a non-buffering receiver. Each acknowledged 9,000 and rejected 1,000 deliberate handler failures. Each export contained 10,000 consumer spans, 1,000 error logs and matching consumed-message and duration counts. With instance detection, live bytes at each 2,500-message checkpoint were 7,291,208, 6,748,112, 6,095,344 and 7,155,952. Peak allocation was 14 MiB.

## Telemetry and failure handling

- **Corrected header types.** Invalid UTF-8 caused the exporter to send OTLP `bytesValue` for a user agent, a captured header and a distributed ID. The [HTTP conventions](https://opentelemetry.io/docs/specs/semconv/http/http-spans/) specify strings for user agents and arrays of strings for captured headers. The bundle now [scrubs invalid bytes](https://www.php.net/manual/en/function.mb-scrub.php) only in telemetry. The regression test failed before the fix and passed afterward. Collector output confirmed `stringValue` with both [OTLP HTTP encodings](https://opentelemetry.io/docs/specs/otlp/). The request and response headers stayed intact.
- **Trace continuity.** Collector Contrib 0.116.1 received exactly 10,200 SERVER spans per sampled run including warm-up, each with the expected W3C trace and parent IDs. All three runs had matching route, status and [duration histogram](https://opentelemetry.io/docs/specs/semconv/http/http-metrics/) counts. All sampled log IDs matched spans. The always-off run exported metrics and logs with no spans. Five real loopback HTTP requests also returned the expected 200, 500, 200, 404 and 200 in sequence.
- **Error semantics.** SERVER 404 status stayed unset. CLIENT 404 and SERVER 500 spans recorded errors. The JSON end-to-end scenario delivered 14 spans in one trace. The DB span budget kept five of 22 operations and reported 17 dropped.
- **Collector faults.** All five [failure checks](../e2e/failures.php) returned successful application responses. Elapsed process times were 0.69 s for connection refusal, 0.60 s for a silent collector with a 500 ms timeout, 0.67 s with outage protection on the first attempt, 0.10 s in the next protected process and 0.08 s for malformed resource attributes. Telemetry can be lost during an outage. See [OpenTelemetry runtime error handling](https://opentelemetry.io/docs/specs/otel/error-handling/).
- **Fatal shutdown.** A separate process attempted a 96 MiB allocation under a 64 MiB limit. It exited 255 as expected. The Collector received the failed request and controller spans with Symfony's `OutOfMemoryError`, one log and a request duration. The process still required replacement.
- **Weaver 0.30.0 against 1.46.0.** The [repository checker](../e2e/conformance/check.php) passed with 64 spans, six span events, 31 metric records, 73 data points and three logs. Raw output contained 100 violation occurrences covered by existing exceptions. Of these, 66 concerned custom or application attributes and 34 concerned deprecated `messaging.system` emitted alongside [`messaging.system.name`](https://opentelemetry.io/docs/specs/semconv/messaging/messaging-spans/). No unexplained violations remained. This run included Console, Scheduler, Messenger, Mailer, HTTP clients, DBAL, Twig, cache and Monolog. AI conventions were outside the registry check.

## Repeating the checks

The temporary app, test containers and raw telemetry were removed. The [existing end-to-end harness](../e2e/README.md) and the new header regression test remain. These commands rerun the repository checks. The profile table above came from the disposable drivers.

```sh
composer validate --strict
composer audit --no-dev
SYMFONY_DEPRECATIONS_HELPER='max[direct]=0' vendor/bin/phpunit --fail-on-deprecation --fail-on-notice
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/php-cs-fixer fix --dry-run --diff --using-cache=no
bash e2e/run.sh
bash e2e/failures.sh
bash e2e/conformance/run.sh
```

This earlier run used PHP 8.5.6. The [4.3 follow-up](4.3.md#verification) covers concurrent FrankenPHP workers and a SQLite queue. Additional coverage would be useful for PHP-FPM, gRPC, native Protobuf, external brokers and databases, live cloud services and longer soaks on the intended deployment host.
