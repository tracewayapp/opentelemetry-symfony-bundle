# Troubleshooting with Traceway Doctor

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

Once the probe succeeds, send a request to an instrumented route and look
for the resulting trace in your backend.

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
| `--skip-network` | Off | Skip checks that perform network I/O. |
| `--only` | All checks | Supply comma-separated check names. The command rejects an empty list or an unknown name before running checks. |
| `--fail-on` | `error` | Set the failure threshold. Use `warning` to flag warnings in CI. |
| `--timeout` | `1.0` | Set a positive, finite probe timeout in seconds. |

To isolate service naming and endpoint configuration, run these checks.

```console
$ php bin/console traceway:doctor --only=service_name,otlp_endpoint_configured
```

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

In 4.3, `--skip-network` and `--format=json` both suppress the command's
own console span. This prevents an extra export from contacting the
receiver or appending a span to your JSON. Use `--skip-network` to suppress
the connectivity probe itself. Other application listeners and exporters
can still run.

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

[fpm]: ../DEPLOYMENT.md#php-fpm
[env]: configuration.md#environment-variables
[xray]: aws-xray.md
