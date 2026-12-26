# Deploying the Bundle

Use this guide after you've [installed the bundle][install] and chosen an
OTLP receiver. The same application may have several PHP environments.
Check the web server, console and Messenger workers separately.

## Configure the Application

Install the dependencies from your project's lock file as part of your
[Symfony deployment][deployment]. Include the OTLP exporter and HTTP client
in your production dependencies.

```console
$ composer install --no-dev --optimize-autoloader
$ composer check-platform-reqs --no-dev
```

See the [receiver and Kubernetes examples](docs/deployment-examples.md)
for service-specific settings and secret injection. Set `OTEL_SERVICE_NAME`
explicitly in each deployment. If an older Flex recipe put the literal
`%project_name%` in Dotenv, the bundle gives a configured `service.name`
priority and otherwise uses the named Composer root package when available.
An existing process variable or a provider initialized before Symfony boots
takes precedence.

Set the following values in your deployment environment. This example uses
a Collector on the same host as PHP. In a container, use the Collector's
network address.

```dotenv
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_SERVICE_NAME=bookshop
OTEL_TRACES_EXPORTER=otlp
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
OTEL_EXPORTER_OTLP_TIMEOUT=1000
```

For a remote receiver, use its HTTPS endpoint and store credentials in your
deployment's secret store. For example, Traceway Cloud uses the base URL
`https://cloud.tracewayapp.com/api/otel`. You can supply the Authorization
header through [Symfony Secrets and the bundle's SDK settings][sdk].

Choose a timeout that accommodates your receiver. The example allows
1,000 milliseconds. If keeping workers available takes priority over
retaining every batch, enable [outage protection][outage].

```yaml
# config/packages/prod/open_telemetry.yaml
open_telemetry:
    traces:
        excluded_paths: ['/health', '/_profiler', '/_wdt']
    sdk:
        outage_protection:
            enabled: true
```

During a pause, the bundle discards exports to the affected endpoint. It
doesn't replay those batches when the receiver recovers.

### Choose Your PHP Extensions

The bundle can trace requests without a native tracing extension. If export
takes a significant share of worker time, [benchmark native Protobuf][perf].
Both OTLP HTTP encodings use the Protobuf library.

```console
$ pecl install protobuf
$ php --ri protobuf
```

Enable the extension in the PHP configuration used by each runtime.
`php --ri` checks the CLI installation only. If you also use
`ext-opentelemetry`, check for [overlapping instrumentation][overlap].

## PHP-FPM

[PHP-FPM][fpm] clears inherited environment variables by default. Keep that
isolation and pass the settings your application needs through the pool
configuration. For example, add these entries to the existing pool section
when the FPM service receives the corresponding variables.

```ini
; /etc/php/8.5/fpm/pool.d/www.conf
env[OTEL_PHP_AUTOLOAD_ENABLED] = "true"
env[OTEL_SERVICE_NAME] = $OTEL_SERVICE_NAME
env[OTEL_TRACES_EXPORTER] = $OTEL_TRACES_EXPORTER
env[OTEL_EXPORTER_OTLP_ENDPOINT] = $OTEL_EXPORTER_OTLP_ENDPOINT
env[OTEL_EXPORTER_OTLP_PROTOCOL] = $OTEL_EXPORTER_OTLP_PROTOCOL
env[OTEL_EXPORTER_OTLP_TIMEOUT] = $OTEL_EXPORTER_OTLP_TIMEOUT
```

Alternatively, let Symfony load the settings from its environment files.
The bundle can initialize the SDK at kernel boot. Use the process environment
when code needs tracing before that point.

Validate the pool configuration before reloading FPM. The following commands
use Debian-style names for PHP 8.5. Adjust them for your installation.

```console
$ sudo php-fpm8.5 -t
$ sudo systemctl reload php8.5-fpm
```

FPM can reuse a worker process for many requests. PHP still runs request
shutdown handlers after each request. If you export metrics, check whether
your backend accepts [delta measurements][temporality].

## Worker Runtimes (FrankenPHP, RoadRunner, Swoole)

A persistent kernel keeps services and telemetry providers alive across
requests. Set the environment on the server process and restart the workers
after changing it. In a custom runtime, call `Kernel::terminate()` after
sending the response and let Symfony reset services between requests.

| Signal | What to check |
| --- | --- |
| Traces | Keep `traces.flush.enabled` on for predictable delivery after responses, commands and idle Messenger loops. |
| Logs | Enable log export explicitly. Verify that records from the last message reach the backend when the worker becomes idle. |
| Metrics | Keep `metrics.flush.enabled` on. The default interval follows `OTEL_METRIC_EXPORT_INTERVAL`. Check the [flush lifecycle][flush] before changing it. |

Give every independent writer of cumulative metrics its own
`service.instance.id`. If the platform doesn't provide one, enable the SDK
detector in the worker environment. Preserve any other detectors you need.

```dotenv
OTEL_PHP_DETECTORS=env,host,os,process,service_instance
```

For Messenger, [restart your consumers][messenger] as part of the release.
If your process manager restarts workers automatically, ask the current
workers to finish their active messages and stop.

```console
$ APP_ENV=prod php bin/console messenger:stop-workers
```

## Code That Runs in Fibers

When you create a [Fiber][fibers], decide which trace should own its work.
Wrap the callable while the parent span is active.

```php
use Traceway\OpenTelemetryBundle\FiberContext;

$fiber = new \Fiber(FiberContext::wrap($work));
$fiber->start();
```

The wrapper activates the captured context when work starts and detaches it
when work returns or throws. The caller can suspend and resume the Fiber.
Avoid storing the wrapped callable in a long-lived service because it holds
the captured context.

Without a context, the PHP SDK can warn or fall back to the main thread.
Symfony debug mode can turn that warning into an exception. The bundle
skips instrumentation such as Doctrine queries and manual spans in an
unbound Fiber. Wrap the callable to keep the trace connected, including
when other libraries read the SDK context.

On a non-threaded PHP build with FFI, the SDK can also follow Fibers with
`OTEL_PHP_FIBERS_ENABLED=true`. If `ffi.enable` is `preload`, preload
`vendor/autoload.php` outside the CLI. On threaded builds such as
FrankenPHP, use the wrapper.

## Verify the Deployment

1. Run the container checks and [diagnostics][doctor] with the production
   configuration. With `symfony/http-client` installed, the OTLP/HTTP
   connectivity probe uses your configured headers.
2. Load a known route that isn't excluded. Find the trace by service name,
   route and time in the backend.
3. If you use Messenger, dispatch a test message and check the consumer span
   or its link to the producer.
4. If metrics are enabled, send several requests and check the next export.
   Confirm that cumulative writers have distinct instance IDs.

```console
$ APP_ENV=prod APP_DEBUG=0 php bin/console lint:container
$ APP_ENV=prod APP_DEBUG=0 php bin/console traceway:doctor
```

## Troubleshooting

| Symptom | First check |
| --- | --- |
| The console works but HTTP requests produce no traces | Compare the FPM pool or server environment with the CLI. Check the SDK flag, loaded extensions and last worker restart. |
| FPM won't reload | Run the FPM configuration test. Check the active pool, quoted values and service logs. |
| The receiver rejects exports | Check the protocol, port, base URL and credentials. An HTTP 401 or 403 can also start an outage cooldown. |
| Traces arrive twice | Check for overlapping automatic instrumentation. |
| Worker metrics arrive only at shutdown | Check the flush interval and whether the runtime dispatches termination events. |

Avoid dumping the environment or exporter headers to a file or a public
diagnostic page. A report can contain private hostnames and identifiers.
Review it before attaching it to a support request.

[install]: README.md#installation
[deployment]: https://symfony.com/doc/current/deployment.html
[sdk]: docs/configuration.md#sdk-settings
[outage]: docs/configuration.md#when-the-collector-is-down
[perf]: docs/performance.md
[overlap]: docs/doctor.md#running-alongside-contrib-auto-instrumentation
[fpm]: https://www.php.net/manual/en/install.fpm.configuration.php
[temporality]: docs/metrics.md#choosing-a-temporality
[flush]: docs/metrics.md#when-measurements-are-exported
[messenger]: https://symfony.com/doc/current/messenger.html#deploying-to-production
[fibers]: https://www.php.net/manual/en/language.fibers.php
[doctor]: docs/doctor.md
