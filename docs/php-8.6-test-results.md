# PHP 8.6 Production Test Results

**December 26, 2026** · Revision `d5a8945` plus the fixes listed below.

We ran a temporary Symfony 8.2.2 shop on PHP 8.6.1 with live PostgreSQL,
Redis and RabbitMQ. An identical copy without the bundle served as the
control. The bundle changed no response and we found no memory leak in it.
No telemetry was missing after a worker received `SIGTERM`. The run found
three defects. All three are fixed and have regression tests.

This report covers areas left open by the [4.3 verification][later]: PHP 8.6,
PHP-FPM, live brokers, native memory and the GenAI conventions.

## Defects Found and Fixed

| Defect | Effect before the fix |
| --- | --- |
| Invalid UTF-8 in a span name or log context key | The OTLP exporter dropped the **whole batch**. Logging submitted form fields as context let any client trigger it. SQL with a Latin-1 table name did the same to traces. |
| Invalid UTF-8 in `url.path`, `url.full` and `db.query.text` | The values were exported as bytes. The conventions require strings. |
| `mb_strcut()` without the mbstring extension | Recording AI content threw an `Error` into the application. Symfony's polyfill lacks this function and the official `php:8.6` image ships without mbstring. |

Names, keys and values are now scrubbed in `Util\Utf8`. It also truncates
text without `mb_strcut()`. Log attributes with an empty key are skipped
because OpenTelemetry forbids them. `composer.json` now declares
`symfony/polyfill-mbstring`, which the bundle already used indirectly.

## Setup

| Component | Version or setting |
| --- | --- |
| Runtime | PHP 8.6.1, PHP-FPM with four static children behind nginx 1.29, Linux arm64 in Docker |
| Symfony | FrameworkBundle, HttpKernel and Messenger 8.2.2, SecurityBundle, Twig 3.32.1, AiBundle 1.0.0-BETA1 |
| Data | DBAL 4.6.0, ORM 3.8.0, PostgreSQL 17, Redis 7, RabbitMQ 4 |
| OpenTelemetry | API 1.14.0, SDK 1.21.0, OTLP exporter 1.8.0, Collector Contrib 0.167.0 |
| Bundle settings | Traces with kernel detail, all metrics and `info` logs enabled |

## Same Behavior with and without the Bundle

We sent 73 requests to both copies and compared status, headers and body,
ignoring dates, generated IDs and trace headers. **There were no differences.** The set included uncaught errors, streams that
fail midway, `exit()`, memory exhaustion, execution timeouts, fragments,
fibers, leaked scopes, malformed trace headers and raw non-UTF-8 input.
Status codes also matched with Redis stopped, and with PostgreSQL and
RabbitMQ stopped together.

The Collector output contained none of the planted passwords or tokens.

## Memory

| Workload | With the bundle | Without |
| --- | --- | --- |
| One reused kernel, 12,000 mixed requests, RSS from first to last checkpoint | 69,888 to 69,892 KiB | 58,244 to 58,260 KiB |
| PHP-FPM, 10,000 requests, largest change in a child after the first round | 64 KiB | 32 KiB |
| Messenger, about 6,000 broker messages, RSS over the last 45 seconds | 75.1 to 75.2 MB | 58.4 MB |

All 12,000 requests of the first test kept their own trace and parent. No
scope stayed active after a request.

A forced cache miss on every request grew the PHP heap by about 415 bytes
per miss. The copy without the bundle grew by 416 bytes, so the cause lies
elsewhere in the application stack. We did not identify it.

## Overhead under PHP-FPM

Each value is the median of three rounds. One connection shows the latency
a client sees. Four connections keep all four children busy and show
capacity, including the export after each response.

| Configuration | `/ping` p50 | `/books/{id}` p50 | `/ping` req/s, saturated | `/books/{id}` req/s, saturated |
| --- | ---: | ---: | ---: | ---: |
| Without the bundle | 1.01 ms | 4.67 ms | 1,441 | 461 |
| `OTEL_SDK_DISABLED=true` | 1.40 ms | 5.24 ms | 1,014 | 419 |
| Traces off by sampler, metrics and logs on | 2.66 ms | 6.96 ms | 402 | 238 |
| Protobuf with `ext-protobuf` | 2.83 ms | 6.80 ms | 550 | 246 |
| JSON, pure PHP | 3.38 ms | 7.53 ms | 303 | 172 |
| Protobuf, pure PHP | 3.57 ms | 7.47 ms | 282 | 159 |

No request failed. The sampler row used pure PHP Protobuf. In a separate
profile of `/ping` with `ext-protobuf`, starting the SDK took 0.8 to 1 ms per
request and exporting after the response about 1.9 ms. Handling the request
itself took 0.34 ms longer than without the bundle. A persistent worker
avoids the start-up cost.

## Collector Outages

The export timeout was 1,000 ms and four clients kept all children busy.
Every request succeeded. Each row covers 24 to 200 requests.

| State of the Collector | p50 | p99 |
| --- | ---: | ---: |
| Healthy | 11 ms | 51 ms |
| Accepts connections and never answers | 3,037 ms | 3,044 ms |
| Stopped | 1,622 ms | 1,917 ms |
| Never answers, [outage protection][outage] enabled | 8 ms | 1,026 ms |

**Enable outage protection under PHP-FPM.** Without it each request holds
its child until every signal has timed out, which can exhaust the pool.

A worker stopped by `SIGTERM` exited with status 0. The Collector received
spans for 748 distinct deliveries and `messaging.client.consumed.messages`
also counted 748. The queue was 739 messages shorter. We attribute the other
nine to redeliveries of messages the handler rejects on purpose.

## Conventions and Standards

| Check | Result |
| --- | --- |
| Weaver 0.30.0, semantic conventions 1.46.0 | 11,710 spans. No violation in HTTP, database, messaging or CLI attributes. The rest are [bundle attributes][own], application log keys and `gen_ai.*`, which moved to its own registry. |
| Weaver 0.30.0, GenAI conventions 0.1.0 | One finding. `gen_ai.main_agent.id` is missing from the resource and Symfony AI provides no such value. We removed the unused A2A and MCP groups and corrected an example value so that Weaver could load the registry. |
| Symfony coding standards | PHP CS Fixer found nothing to change in 305 files. PHPStan level 10 reported no errors. |
| Container and configuration | `lint:container`, `lint:yaml`, `lint:twig` and `config:dump-reference` passed. The doctor reported no errors. |

| PHP | Symfony | DBAL | Tests | Skipped | Failures |
| --- | --- | --- | ---: | ---: | ---: |
| 8.6.1 | 8.2.2 | 4.6.0 | 1,407 | 28 | 0 |
| 8.5.6 | 8.2.2 | 4.6.0 | 1,407 | 28 | 0 |
| 8.2 | 7.4.27 | 3.10.7 | 1,407 | 48 | 0 |
| 8.1, lowest dependencies | 6.4 | 4.0.0 | 1,405 | 44 | 0 |

The Collector, outage, conformance and FrankenPHP scenarios in [`e2e/`][e2e]
passed as well.

## Open Points

- **PHP 8.6 and `ext-protobuf`.** The stable 5.37.1 release does not compile
  on PHP 8.6. We used 5.38.0RC1. The official image no longer has `pecl`.
- **Worker failure logs.** Symfony logs `Error thrown while handling message`
  after the consumer span has ended, so that record has no trace ID.
- **Exceptions as logs.** The conventions now deprecate exception span events
  and suggest an `OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN` switch. The bundle
  still emits span events, which remains the specified default.
- **CI.** The workflow does not test PHP 8.6 yet.

These are local measurements on one machine. Amazon SQS, gRPC export,
profiling and slow leaks over days were outside this run.

[later]: 4.3.md#verification
[outage]: configuration.md#when-the-collector-is-down
[own]: semantic-conventions.md#bundle-specific-attributes
[e2e]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/README.md
