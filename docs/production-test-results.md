# Symfony 8.2 Production Test Results

**December 26, 2026** · Revision `714523e` with the HTTP header correction
described below.

The test application completed 50,000 measured HTTP requests and 20,000
Messenger deliveries. After the header fix, the runs showed no unexpected
application failures, OpenTelemetry scopes left open between operations or
sustained growth in the measured PHP heap.

These results describe the revision and workload on this page. For the
later changes to redaction, messaging attributes, profiling and concurrent
FrankenPHP workers, see the [4.3 verification report][later].

## Deployment Choices

| Finding | Practical implication |
| --- | --- |
| With termination flushing disabled, mean worker time fell from 3.061 to 1.449 ms while p99 rose from 5.909 to 97.972 ms. | Leave flushing enabled when predictable latency matters. Measure tail latency before changing it. |
| Two long-lived writers of cumulative metrics needed distinct instance IDs. | Configure [worker identity][identity] and check the resource attributes at the Collector. |
| The tested revision masked `sig` but initially exported the synthetic value of `token`. | Review [query parameter redaction][privacy]. Version 4.3 expands the default list. |
| HttpFoundation 8.2.2 conflicts with DBAL versions below 4.3. | Check the Composer constraints when selecting a database test matrix. This run used DBAL 4.6.0. |

## Setup and Quality Checks

The temporary shop extended the repository's [conformance scenario][scenario]
with item and memory-exhaustion routes, a front controller and worker
drivers. Composer installed the bundle from a local path repository with
[optimized autoloading][deployment] and no development dependencies in the
application. Symfony debug mode was off.

| Component | Tested version or setting |
| --- | --- |
| Runtime | PHP CLI 8.5.6, macOS arm64, OPcache and SQLite |
| Symfony | FrameworkBundle, HttpKernel and HttpFoundation 8.2.2 |
| OpenTelemetry | API 1.14.0, SDK 1.21.0, OTLP exporter 1.8.0 and semantic conventions 1.46.0 |
| Native extensions | Neither `ext-protobuf` nor `ext-opentelemetry` was loaded. |
| Receiver | OpenTelemetry Collector Contrib 0.116.1 running locally in Docker |

Cache clearing and warm-up, container linting, platform checks and strict
Composer validation passed. The production dependency audit reported no
known advisories at the time of testing.

| Bundle check | Result |
| --- | --- |
| PHPUnit 13.5.6, Symfony 8.2.2, DBAL 4.6.0 | 1,342 passed, 28 skipped, 7,507 assertions |
| DBAL 3.10.7, FrameworkBundle 8.1.15, HttpFoundation 7.4.27 | 1,323 passed, 47 skipped, 7,430 assertions |
| PHPStan level 10 | Zero errors. The Symfony 8.2 header mapper passed separately. PHPUnit covered the DBAL 3 adapters. |
| [Symfony coding standards][standards] | PHP CS Fixer found no required changes in 288 source and test files with caching disabled. |

Both suites treated direct Symfony deprecations, PHP deprecations and
notices as failures. The first skipped 25 DBAL 3 cases and three cases
requiring the AWS package to be absent. The second skipped 43 DBAL 4 cases,
one Symfony 8.2 case and the same three AWS cases.

### Optional Dependency Check

Removing the AWS development package also removed the transitive OTLP
exporter. That exploratory run produced five failures and one error in
tests expecting the installed dependencies. Both missing-package kernel
tests passed. A direct constructor call confirmed the expected
`LogicException` without AWS because the X-Ray constructor test was skipped.
Restoring the declared dependencies produced the passing DBAL 3 result.

## Worker Measurements

Each profile ran in a fresh PHP process with a 64 MiB limit. The driver
reused one kernel for 200 warm-up requests and 10,000 measured requests.
Each group of ten included seven item reads, one streamed response, one
unmatched URL and one intentional controller exception. Item reads used
SQLite, cache, Twig, manual tracing and Messenger dispatch.

The driver checked response status, successful bodies and [scope
detachment][scopes] after every request. Times include request construction,
handling, buffering and termination, including synchronous local export.
They measure serial worker occupancy and exclude delivery to an end user.
Metrics and error log export stayed enabled whenever the SDK was active.

| Profile | Mean ms | p50 ms | p95 ms | p99 ms | Peak PHP allocation |
| --- | ---: | ---: | ---: | ---: | ---: |
| SDK disabled | 0.081 | 0.080 | 0.101 | 0.111 | 8 MiB |
| Always-off trace sampler, Protobuf | 0.354 | 0.166 | 1.971 | 2.893 | 10 MiB |
| Sampled, kernel detail on, Protobuf, flush | 4.206 | 3.961 | 6.433 | 8.170 | 10 MiB |
| Sampled, kernel detail off, JSON, flush | 3.061 | 2.910 | 4.581 | 5.909 | 18 MiB |
| Sampled, kernel detail off, JSON, SDK batching | 1.449 | 0.215 | 1.424 | 97.972 | 14 MiB |

Only the last two rows isolate flush behavior. Other rows change several
settings at once.

### Memory Observations

The driver measured [live PHP memory][memory] after [cycle collection][gc]
every 2,500 requests. In each of the first four profiles the value stayed
identical across all four checkpoints. The sampled Protobuf run held at
6,907,344 bytes.

Batched live usage ranged from 7.26 to 7.87 MB, with 14 MiB reserved at each
checkpoint. Weak maps consistently held one request and zero responses.
These measurements can miss native allocations and slower leaks.

### Messenger Workers

Two [workers with service reset][messenger] each consumed 10,000 synthetic
envelopes from a non-buffering receiver. Each worker acknowledged 9,000 and
rejected 1,000 intentional failures. Each export contained 10,000 consumer
spans, 1,000 error logs and matching message and duration counts.

With instance detection enabled, the four memory checkpoints measured
7,291,208, 6,748,112, 6,095,344 and 7,155,952 live bytes. Peak allocation
was 14 MiB.

## Telemetry and Failure Handling

### Header Types and Redaction

Invalid UTF-8 in a user agent, captured header and distributed ID produced
OTLP `bytesValue` fields. The [HTTP conventions][http] expect strings for
user agents and arrays of strings for captured headers. The fix
[scrubs invalid bytes][scrub] only in telemetry. Request and response
headers stayed unchanged.

The regression test failed before the fix and passed afterward. The
Collector confirmed `stringValue` with both OTLP HTTP encodings.

Adding `token`, `access_token` and `api_key` to
`traces.redacted_query_parameters` masked the synthetic values in incoming
and outgoing URLs. The final Collector output contained none of the test
markers. See the [URL conventions][urls] for the underlying guidance.

### Trace Continuity

The Collector received 10,200 server spans per sampled run, including
warm-up. All three runs preserved W3C trace and parent IDs. Route, status
and duration counts matched. Sampled logs referenced the expected spans.
The always-off sampler exported metrics and logs with zero spans.

Five separate loopback requests returned the expected sequence of HTTP
statuses, 200, 500, 200, 404 and 200. The server 404 left span status unset.
The client 404 and server 500 recorded errors. The JSON end-to-end scenario
delivered 14 spans in one trace. The database budget kept five of 22
operations and reported 17 dropped spans.

### Collector Outages

All five [failure scenarios][failures] completed with successful application
responses. These are elapsed process times. The application can continue
during a receiver outage even if telemetry is lost.

| Scenario | Time |
| --- | ---: |
| Connection refused | 0.69 s |
| Silent receiver, 500 ms timeout | 0.60 s |
| First attempt with outage protection | 0.67 s |
| Next protected process during cooldown | 0.10 s |
| Malformed resource attributes | 0.08 s |

### Fatal Shutdown

A separate process attempted a 96 MiB allocation under a 64 MiB limit.
It exited with status 255 as expected. The Collector received failed
request and controller spans carrying Symfony's `OutOfMemoryError`, one log
and a request duration. The process still required replacement.

### Resource Identity and Conventions

The first doctor report flagged a missing `service.instance.id`. Setting
`OTEL_PHP_DETECTORS=env,host,os,process,service_instance` produced distinct
IDs for the command and worker. The next report showed 12 successful checks,
no warnings or errors, two skipped checks and three informational results.
See the [single-writer rule][writer].

Weaver 0.30.0 checked 64 spans, six span events, 31 metric records, 73 data
points and three logs against semantic conventions 1.46.0. Of the 100
flagged occurrences, 66 involved custom attributes and 34 involved the
deprecated `messaging.system` alongside `messaging.system.name`. The checker
at this revision accounted for all 100. The default [4.3 output][later]
removed the deprecated key.

The scenario covered Console, Scheduler, Messenger, Mailer, HTTP clients,
DBAL, Twig, cache and Monolog. AI conventions were outside the registry check.

## Repeating the Checks

The temporary application, drivers, containers and raw telemetry were
removed. The [end-to-end tests][tests] and header regression test remain.
Run the following repository checks from a checkout with development
dependencies installed. Reproducing the exact table above would also
require recreating the original serial workload.

```console
$ composer validate --strict
$ composer audit --no-dev
$ SYMFONY_DEPRECATIONS_HELPER='max[direct]=0' vendor/bin/phpunit --fail-on-deprecation --fail-on-notice
$ vendor/bin/phpstan analyse --memory-limit=1G
$ vendor/bin/php-cs-fixer fix --dry-run --diff --using-cache=no
$ bash e2e/run.sh
$ bash e2e/failures.sh
$ bash e2e/conformance/run.sh
```

The [4.3 follow-up][later] adds concurrent FrankenPHP workers and a SQLite
queue. Before drawing conclusions for your own deployment, test the PHP
runtime, native extensions, live brokers, databases and export protocols
you use under sustained traffic.

[later]: 4.3.md#verification
[identity]: metrics.md#one-instance-identity-per-worker
[privacy]: configuration.md#what-leaves-your-application
[scenario]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/conformance/scenario.php
[deployment]: https://symfony.com/doc/current/deployment.html
[standards]: https://symfony.com/doc/current/contributing/code/standards.html
[scopes]: https://opentelemetry.io/docs/languages/php/instrumentation/
[memory]: https://www.php.net/manual/en/function.memory-get-usage.php
[gc]: https://www.php.net/manual/en/function.gc-collect-cycles.php
[messenger]: https://symfony.com/doc/current/messenger.html
[http]: https://opentelemetry.io/docs/specs/semconv/http/http-spans/
[scrub]: https://www.php.net/manual/en/function.mb-scrub.php
[urls]: https://opentelemetry.io/docs/specs/semconv/url/
[failures]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/failures.php
[writer]: https://opentelemetry.io/docs/specs/otel/metrics/data-model/#single-writer
[tests]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/README.md
