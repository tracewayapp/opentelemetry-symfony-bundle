# Troubleshooting with Traceway Doctor

For a new application, preview a configuration first. The wizard asks
for a destination, a service name and the signals you want to send.
It prints installation instructions, environment variables and Symfony
configuration. It never asks for credentials or writes files.

```console
$ php bin/console traceway:setup
$ php bin/console traceway:setup --no-interaction --service=checkout-api --backend=collector --signals=all
```

Without interaction, the defaults are `app`, `collector` and `traces`.
Use `--format=json` to skip questions and read `details.environment` and
`details.configuration` separately. Review the output before merging it
into your application. For hosted services, supply the endpoint and
credentials separately. See [deployment and CI examples][deployment].

## Diagnose Missing Traces

If a request doesn't appear in your tracing backend, run the doctor command
in the same environment as the application.

```console
$ php bin/console traceway:doctor
```

You can also run `php bin/console debug:traceway`. Both names invoke the
same command.

The connectivity check runs when you use the OTLP trace exporter. For
OTLP over HTTP it uses `symfony/http-client` to send an empty trace export
with the configured headers. Without that package, it skips the HTTP probe.
For gRPC it opens a TCP connection. That confirms the port is reachable,
but leaves TLS, authentication and gRPC delivery untested.

Once the probe succeeds, [send a test span](#send-a-test-span). Then request
an instrumented route and look for its trace under your application's
service name.

## Read the Report

| Group | What to check |
| --- | --- |
| Runtime | Loaded extensions, assertions and overlapping instrumentation |
| SDK configuration | Service name, exporter, protocol, sampler and active tracer provider |
| Bundle configuration | HTTP client coverage, Messenger, log export and X-Ray settings |
| Connectivity | Receiver address, response status and elapsed time |

Start with errors. A no-op tracer provider usually means the SDK didn't
start. Check `OTEL_PHP_AUTOLOAD_ENABLED=true` and restart long-running
workers after changing their environment. If the CLI succeeds and the web
application still produces no traces, check [PHP-FPM settings][fpm].

If your application has a custom bootstrap, check when it sets the SDK
flag. The SDK reads the process environment during Composer autoloading.
The bundle also recognizes variables loaded later by Symfony Dotenv.
Assigning the flag directly to `$_SERVER` after loading `vendor/autoload.php`
can leave the no-op provider active. Set the flag before loading Composer
or let Symfony Dotenv load it from `.env.local`.

For HTTP 401 or 403, verify the configured credentials. For 404, check the
[base URL and signal-specific paths][env]. If the request times out,
confirm the receiver is reachable from the PHP process.

If the service name is missing, check `OTEL_SERVICE_NAME` first. It takes
precedence over `service.name` in `OTEL_RESOURCE_ATTRIBUTES`. A malformed
entry can cause the SDK to ignore the whole attribute list. For ratio
samplers, set `OTEL_TRACES_SAMPLER_ARG` to a number between 0 and 1.

## Flags

| Option | Default | Purpose |
| --- | --- | --- |
| `--format` | `text` | Select `text` or `json`. |
| `-v`, `--verbose` | Off | Show check names and details in text output. JSON already includes both. |
| `--production` | Off | Include deployment checks and fail on warnings by default. |
| `--skip-network` | Off | Skip checks that perform network I/O. |
| `--only` | Standard checks | Supply comma-separated check names, including individual deployment checks. The command rejects an empty list or an unknown name before running checks. |
| `--fail-on` | `error` | Set the failure threshold. Use `warning` to flag warnings in CI. |
| `--timeout` | `1.0` | Set a positive, finite probe timeout in seconds. |

To isolate service naming and endpoint configuration, run these checks.

```console
$ php bin/console traceway:doctor --only=service_name,otlp_endpoint_configured
```

## Check a Production Deployment

Run the command with the environment and debug settings you plan to deploy.
The `--production` option selects additional checks. Symfony still reads
`APP_ENV` and `APP_DEBUG` as usual.

```console
$ APP_ENV=prod APP_DEBUG=0 php bin/console traceway:doctor --production -v
```

| Check | What it tells you |
| --- | --- |
| `production_runtime` | Whether the bundle is disabled or Symfony debug mode is on. The CLI can use a different PHP configuration from PHP-FPM. |
| `exporter_timeout` | Which OTLP signals have an invalid timeout or allow more than 1,000 ms per attempt. Signal-specific settings take precedence. |
| `outage_protection` | Whether the bundle registered OTLP/HTTP outage protection and how many seconds remain in each active cooldown. Reading the report leaves the cooldown unchanged. |
| `log_correlation` | Whether the Monolog trace context processor is enabled and MonologBundle is registered. Check that your formatter includes `extra.trace_id` and `extra.span_id`. |

The 1,000 ms threshold is a starting point for a nearby Collector. A
PHP-FPM worker can still be busy exporting after it returns a response.
Measure worker availability while the receiver is slow or unavailable.
Set `OTEL_EXPORTER_OTLP_TIMEOUT` in **milliseconds** and review overrides
for traces, metrics and logs. The doctor's `--timeout` only controls its
own probe, in **seconds**.

Use `--production --fail-on=error` if your deployment accepts warnings.
Add `--skip-network` to inspect local configuration without probing the
receiver.

## Inspect Configuration and Instrumentation

```console
$ php bin/console traceway:debug:config
$ php bin/console traceway:debug:instrumentation --format=json
```

`traceway:debug:config` shows selected bundle switches and SDK environment
settings visible to this PHP process. It omits endpoints, header values,
resource attributes and the service name. If `OTEL_CONFIG_FILE` is set,
the command omits the SDK variables that the file replaces.

`traceway:debug:instrumentation` counts instrumentation services registered
while Symfony compiled the container. A zero count can mean an integration
is disabled or its dependency is missing. A registration alone cannot
confirm that your application calls that service or exports its spans.
Neither debug command sends a probe.

## Inspect a Trace Locally

You can see how the tracing helper handles nested operations without
setting up a receiver.

```console
$ php bin/console traceway:debug:trace
$ php bin/console traceway:debug:trace --error --format=json
```

The command captures a sample request and its child span in memory using
a separate SDK provider. Compare `details["child.parent_span_id"]` with
`details["root.span_id"]`. They should match. With `--error`, the child
throws a simulated exception and the parent handles it. The child reports
an error while the parent keeps its default status. A successful simulation
returns `0`, including when you request the error case.

## Measure Local Span Overhead

```console
$ php bin/console traceway:benchmark --iterations=10000 --format=json
```

After 100 warm-up calls, the command times a counter increment with and
without a sampled span around it. It accepts 1 to 100,000 iterations and
defaults to 1,000. `overhead_ns_per_call` is the difference between the two
averages. `retained_bytes_delta` compares PHP heap use after cycle collection
before and after the traced loop.

Run several samples with the same PHP settings. Small timing or memory
differences can reflect normal runtime variation. The benchmark excludes
application processors, exporters and network latency. Use a long-running
worker test to investigate memory growth under real traffic.

## Send a Test Span

Use this command to check how the receiver handles an actual trace.
Install `symfony/http-client` before running the probe, including a dry
run. The command uses Symfony's client even if your application sends
telemetry through Guzzle. The default `http/protobuf` protocol also needs
`open-telemetry/exporter-otlp`.

Start with a dry run to prepare the request locally.

```console
$ php bin/console traceway:test-export --skip-network
$ php bin/console traceway:test-export --timeout=2 --format=json
```

The second command sends one `traceway.test-export` span under the service
name `traceway-test`. Use `--signal` to check another receiver.

| Option | What the command sends |
| --- | --- |
| `--signal=traces` (default) | One internal span |
| `--signal=metrics` | One `traceway.test_export` gauge point with value 1 |
| `--signal=logs` | One informational log with the body `Traceway export probe` |
| `--signal=all` | All three records, with the log and gauge exemplar linked to the span |

```console
$ php bin/console traceway:test-export --signal=all --skip-network
$ php bin/console traceway:test-export --signal=all --format=json
```

The command prepares all selected requests before sending the first one.
It checks the exporter, protocol, endpoint and headers for each signal.
If a selected exporter is disabled or unsupported, the command sends
nothing. Once sending begins, each signal gets one attempt even if an
earlier request fails. Check `details["metrics.status"]` and the corresponding
entries for traces and logs. The combined probe reports the trace ID in
`details["traces.trace_id"]`. A single trace probe keeps `details.trace_id`.

The probe reads the OTLP endpoint, headers and TLS settings for each
signal. It uses a separate HTTP client, bypasses sampling, application
processors and outage cooldowns, and follows no redirects. The timeout
defaults to one second **per request** and accepts positive values up to
30 seconds. With `--signal=all`, allow for three sequential requests.

You can use `http/json` too. The command declines to send when Traceway or
the SDK is disabled, when any selected exporter is outside OTLP/HTTP, or when
`OTEL_CONFIG_FILE` supplies the destination.

After an [OTLP acknowledgement][otlp] the command prints the trace ID.
Search your backend for that ID to verify storage. A Collector can accept
a span and later drop it in a processor or fail to forward it. If you see
a warning, check the Collector logs. The command keeps response text out
of the report.

The setup, debug, benchmark and test export commands all accept
`--format=text` and `--format=json`. Their JSON contains `version`,
`exit_code`, `message` and `details`. Exit code `0` means success, including a dry run with
`details.skipped` set to `true`. An unsupported configuration, transport
failure, invalid acknowledgement or rejected record returns `1`. An
invalid option value returns `2`.

## CI Usage

For a build without access to the receiver, check the local configuration
and use the command's exit status directly.

```console
$ php bin/console traceway:doctor --skip-network --fail-on=warning --format=json
```

The command returns `0` on success, `1` when a finding meets the threshold
and `2` for an invalid option value. Successful and skipped checks never
fail a report.

| Threshold | Findings that return `1` |
| --- | --- |
| `error` (default) | Errors |
| `warning` | Warnings and errors |
| `info` | Informational findings, warnings and errors |

The bundle skips its own console span for all seven diagnostic commands,
including the doctor's alias. Use `--skip-network` with `traceway:doctor`
or `traceway:test-export` to skip the probe itself. Other application
listeners and exporters can still run when Symfony boots or shuts down.

The JSON document has three top-level fields.

| Field | Contents |
| --- | --- |
| `version` | Integer report format version, currently `1` |
| `summary` | Counts for `ok`, `warning`, `error`, `skipped` and `info`, plus `exit_code` |
| `checks` | List of results with `name`, `group`, `status`, `message`, `remediation` and `details` |

Use `name` and `status` for automation. Human-readable messages can change.
If you pipe the report to a JSON processor, preserve the doctor's exit code
in your CI script.

## Running Alongside Contrib Auto-Instrumentation

If you see two spans for one operation, run the overlap check.

```console
$ php bin/console traceway:doctor --only=contrib_instrumentation_overlap
```

With `ext-opentelemetry` loaded, the check compares installed contrib
packages with enabled bundle features. It suggests a value for
`OTEL_PHP_DISABLED_INSTRUMENTATIONS`. Keep existing exclusions and disable
only the instrumentation you want the bundle to handle.

The first column below omits the common `open-telemetry/opentelemetry-auto-`
package prefix.

| Package suffix | Disable name | Potential overlap |
| --- | --- | --- |
| `symfony` | `symfony` | Incoming requests, HttpClient and Messenger |
| `guzzle` | `guzzle` | Guzzle calls |
| `psr18` | `psr18` | PSR-18 calls |
| `http-async` | `http-async-client` | HTTPlug calls through HttpClient |
| `curl` | `curl` | Underlying cURL requests |
| `doctrine` | `doctrine` | DBAL queries |
| `pdo`, `mysqli`, `postgresql` | Corresponding driver name | Driver calls underneath DBAL |
| `psr6`, `psr16` | `psr6`, `psr16` | Cache operations |
| `psr3` | `psr3` | Log correlation or export |

For example, if you use the bundle for Symfony and Guzzle, set the following
value in the process environment and restart your workers.

```dotenv
OTEL_PHP_DISABLED_INSTRUMENTATIONS=symfony,guzzle
```

You can keep unrelated instrumentation such as MongoDB enabled.

## With a Configuration File

When `OTEL_CONFIG_FILE` selects a declarative SDK configuration, the doctor
skips checks for environment variables the SDK ignores. Put SDK settings
in that file. Bundle options that work by setting SDK environment variables,
including `metrics.temporality`, won't override it. In particular, review
[the X-Ray ID generator][xray] because it builds a replacement tracer provider.

## Extending with Custom Checks

Suppose you want every deployment to identify its release. The following
check warns when `APP_VERSION` is absent.

```php
// src/Doctor/ReleaseVersionCheck.php
namespace App\Doctor;

use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class ReleaseVersionCheck implements CheckInterface
{
    public function name(): string
    {
        return 'release_version';
    }

    public function label(): string
    {
        return 'Application release';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Bundle;
    }

    public function run(CheckContext $context): CheckResult
    {
        if (null === $context->env->get('APP_VERSION')) {
            return CheckResult::warning(
                $this->name(),
                'The application version is missing.',
                'Set APP_VERSION in your deployment environment.',
            );
        }

        return CheckResult::ok($this->name(), 'Application version set.');
    }
}
```

Symfony autoconfiguration adds the `traceway.doctor.check` tag. If you've
disabled autoconfiguration, add it to the service definition yourself.

```yaml
# config/services.yaml
services:
    App\Doctor\ReleaseVersionCheck:
        tags: ['traceway.doctor.check']
```

Implement `NetworkCheckInterface` for a check that contacts another service.
This lets the runner honor `--skip-network`. Use
`$context->networkTimeoutSeconds` to respect the requested timeout.
Implement `ProductionCheckInterface` to run a check only with
`--production` or an explicit `--only` selection.

[fpm]: ../DEPLOYMENT.md#php-fpm
[deployment]: deployment-examples.md
[otlp]: https://opentelemetry.io/docs/specs/otlp/#otlphttp-response
[env]: configuration.md#environment-variables
[xray]: aws-xray.md
