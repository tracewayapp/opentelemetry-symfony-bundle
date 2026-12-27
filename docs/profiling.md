# Profiling HTTP Requests

A trace can show that a controller took two seconds. A profile can show
which PHP functions were running during those two seconds. The bundle uses
[Excimer][excimer] to sample the main request and sends a [pprof][pprof]
profile to [Grafana Pyroscope][ingest]. Traces, metrics and logs continue
through your OpenTelemetry SDK.

## Start with a Small Sample

Install `ext-excimer` and `ext-curl` in the PHP runtime that serves your
requests. Set `PYROSCOPE_URL` to the base URL of a trusted Pyroscope
instance or reverse proxy. The bundle appends `/ingest`. Use HTTPS outside
a trusted local network. The URL must use HTTP or HTTPS and contain no
credentials, query string or fragment.

The following example samples one percent of main requests with a recording
span. Set `PROFILE_REQUESTS=1` in your environment to allow sampling.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    profiling:
        enabled: true
        active: '%env(bool:PROFILE_REQUESTS)%'
        endpoint: '%env(PYROSCOPE_URL)%'
        application: bookshop
        request_rate: 0.01
```

Profiling is disabled by default. Once enabled, `active` defaults to
`true` and `request_rate` defaults to `0.0`. At that rate only an
[authorized diagnostics request][diagnostics] can start a profile.
Random sampling grants no diagnostics permissions. Set `active` to
`false` to suspend both kinds of profiling while leaving diagnostics
available. Restart persistent workers after changing environment variables.

A [runtime switch](4.5.md#change-tracing-within-a-worker) can also veto
an individual profile. The bundle calls `isActive('profiling', 'request')`
after sampling or diagnostics authorization, before starting Excimer.
Routing may still be in progress. Use the request path if you need to
exclude an endpoint at this stage.

| Sampling option | Default | How to choose |
| --- | --- | --- |
| `request_rate` | `0.0` | Use a fraction from 0 to 1. Start low and check worker CPU and memory. |
| `clock` | `wall` | Wall time includes waits. Use `cpu` to sample CPU time when Excimer exposes `EXCIMER_CPU`. |
| `frequency` | `50` | Choose 1–500 samples per second. At 50 Hz a request can finish before the first 20 ms tick. |
| `max_depth` | `128` | Limit each stack to 1–512 frames. |
| `max_samples` | `1000` | Stop sampling after 1–10,000 entries. |

The encoder reads Excimer frames directly and combines identical stacks.
It skips empty profiles and profiles with more than 512 KiB of distinct
stack text. Function names and file paths can reveal application structure.
Restrict access to the receiver, storage and dashboards.

## Choose When to Wait for Pyroscope

The default transport sends the profile during `kernel.terminate` and waits
up to `timeout_ms` for a successful HTTP response. The default is 100 ms,
with a range of 1–1,000 ms. This keeps the behavior of version 4.4.

If the receiver takes time to acknowledge a profile, enable asynchronous
delivery. For example, a worker can allow up to four outstanding requests
and spend up to five milliseconds trying to send each body.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    profiling:
        enabled: true
        endpoint: '%env(PYROSCOPE_URL)%'
        application: bookshop
        request_rate: 0.01
        async: true
        upload_deadline_ms: 5
        max_in_flight: 4
        timeout_ms: 100
```

This mode uses [cURL multi][curl] and requires a libcurl build with
asynchronous DNS. Put a receiver near the application. DNS, TCP and TLS
setup all consume the upload budget.

* `upload_deadline_ms` accepts 1–100 ms. The worker drives the transfer
  until cURL reports that it sent the whole body, the request completes
  or the smaller of the two time limits expires. It cancels incomplete
  uploads. The deadline covers network progress. Sampling, encoding,
  scheduling and custom provider work can add time.
* `max_in_flight` accepts 1–16 uploads per worker. A full queue skips new
  profiles. The bundle keeps cURL handles for outstanding responses and
  never retains the request or span for delivery. It does not retry.
* `timeout_ms` still limits the overall cURL transfer. Persistent workers
  check for completions and expired transfers on subsequent profiling
  attempts, termination and service reset. Idle workers have no background
  thread. Outstanding handles stay bounded until the next check.
* At shutdown, including the end of a PHP-FPM request, the transport makes
  one final check and releases the remaining handles without waiting.
  Use synchronous delivery when you require confirmation from the receiver.

Custom runtimes must invoke [kernel termination][terminate] and reset
services between requests. Resetting an unfinished request stops the
profiler and discards its samples.

## Find the Profile for a Trace

Configure [span profiles in Grafana][links]. Each pprof sample carries
`trace_id` and `span_id`. The request span receives `pyroscope.profile.id`
with its own span ID after a successful synchronous upload or a complete
asynchronous handoff. These identifiers stay out of the series labels.

An asynchronous link can appear before Pyroscope has stored the profile.
A later rejection cannot update an [ended span][span]. Check the health
metrics below if a link has no data.

## Add Labels

Use labels with a small, predictable set of values. For example, group
several routes under the same application area.

```php
// src/Observability/AreaLabels.php
namespace App\Observability;

use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\Profiling\ProfileLabelProviderInterface;

final class AreaLabels implements ProfileLabelProviderInterface
{
    public function labels(Request $request): array
    {
        $area = match ($request->attributes->get('_route')) {
            'cart_show', 'checkout' => 'checkout',
            'product_list', 'product_show' => 'catalog',
            default => 'other',
        };

        return ['area' => $area];
    }
}
```

Symfony autoconfiguration registers the provider. With autoconfiguration
disabled, use the [service tag][tags] `traceway.profile_label_provider`.
Providers run at termination for nonempty profiles. Higher priority
providers run first and the first valid value for each key wins.

**Labels are visible in the ingestion URL.** Avoid personal data, user IDs,
raw URLs, credentials and request input. The bundle checks up to 32
candidate pairs and keeps at most eight labels. Keys start with an ASCII
letter and contain up to 32 letters, digits or underscores. Values contain
1–64 ASCII letters, digits, underscores, dots or hyphens and start with
a letter, digit or underscore. The bundle drops invalid pairs, credential
keys, [redacted fields][privacy], reserved identifiers and values shaped
like trace or span IDs. Review the possible values of every provider.

## Use a Custom Transport

Set `transport` to the service ID of a class implementing
`ProfileTransportInterface`. The service replaces the built-in uploader.
It needs neither `ext-curl` nor `endpoint`. Excimer is still required.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    profiling:
        enabled: true
        application: bookshop
        request_rate: 0.01
        transport: App\Observability\ProfileTransport
```

For example, if your application already has a bounded queue whose
`tryEnqueue()` method returns a boolean, adapt it to the transport interface.

```php
// src/Observability/ProfileTransport.php
namespace App\Observability;

use Traceway\OpenTelemetryBundle\Profiling\Profile;
use Traceway\OpenTelemetryBundle\Profiling\ProfileDelivery;
use Traceway\OpenTelemetryBundle\Profiling\ProfileTransportInterface;

final class ProfileTransport implements ProfileTransportInterface
{
    public function __construct(private readonly ProfileQueue $queue)
    {
    }

    public function send(Profile $profile): ProfileDelivery
    {
        return $this->queue->tryEnqueue($profile)
            ? ProfileDelivery::Pending
            : ProfileDelivery::Full;
    }
}
```

`Profile` contains the binary pprof `body`, `application`, filtered `labels`,
Unix `startNanoseconds` and `durationNanoseconds`. Preserve the binary payload
when serializing it. Return `Accepted` after acknowledgment, `Pending` after
handing off the complete payload, or `Full`, `TimedOut` or `Failed` when
delivery fails. Your transport owns its timeouts, capacity, worker cleanup
and reporting of deferred failures.

## Check Delivery

Enable `metrics.enabled` and `metrics.health`. Group the
`traceway.instrumentation.events` counter by `traceway.reason`.

| Reason | What to check |
| --- | --- |
| `profile.configuration` | Check the resolved base URL. |
| `profile.unavailable` | Check Excimer, the clock and cURL capabilities in the serving runtime. |
| `profile.labels.failure` | Check provider construction and label generation. Other labels can still be sent. |
| `profile.upload.full` | Check receiver latency and reduce the sampling rate. |
| `profile.upload.timeout` | Check how long it takes to establish a connection and send the body. |
| `profile.upload.failure` | Check transport errors, overall timeouts and non-2xx responses. |
| `profile.upload.unconfirmed` | A complete upload had no acknowledgment at shutdown. This can occur with PHP-FPM. |
| `profile.failure` | Check profile encoding and custom transport exceptions. |

[excimer]: https://github.com/wikimedia/php-excimer
[pprof]: https://github.com/google/pprof/blob/main/proto/profile.proto
[ingest]: https://grafana.com/docs/pyroscope/latest/reference-server-api/#ingestion
[diagnostics]: 4.3.md#configure-access
[curl]: https://www.php.net/manual/en/function.curl-multi-exec.php
[terminate]: https://symfony.com/doc/current/components/http_kernel.html#the-kernel-terminate-event
[links]: https://grafana.com/docs/pyroscope/latest/configure-client/trace-span-profiles/
[span]: https://opentelemetry.io/docs/specs/otel/trace/api/#span
[tags]: https://symfony.com/doc/current/service_container/tags.html
[privacy]: privacy.md
