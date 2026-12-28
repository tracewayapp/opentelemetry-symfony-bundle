<p align="center">
  <a href="https://tracewayapp.com">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/tracewayapp/traceway/main/Traceway%20Logo%20White.png" />
      <source media="(prefers-color-scheme: light)" srcset="https://raw.githubusercontent.com/tracewayapp/traceway/main/Traceway%20Logo.png" />
      <img src="https://raw.githubusercontent.com/tracewayapp/traceway/main/Traceway%20Logo.png" alt="Traceway Logo" width="200" />
    </picture>
  </a>
</p>

# OpenTelemetry Symfony Bundle

[![CI](https://github.com/tracewayapp/opentelemetry-symfony-bundle/actions/workflows/ci.yml/badge.svg)](https://github.com/tracewayapp/opentelemetry-symfony-bundle/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/tracewayapp/opentelemetry-symfony-bundle/graph/badge.svg)](https://codecov.io/gh/tracewayapp/opentelemetry-symfony-bundle)
[![Packagist Version](https://img.shields.io/packagist/v/traceway/opentelemetry-symfony.svg)](https://packagist.org/packages/traceway/opentelemetry-symfony)
[![Packagist Downloads](https://img.shields.io/packagist/dt/traceway/opentelemetry-symfony.svg)](https://packagist.org/packages/traceway/opentelemetry-symfony)
[![PHP Version](https://img.shields.io/badge/php-%3E%3D8.1-8892BF.svg)](https://php.net)
[![Symfony Version](https://img.shields.io/badge/symfony-%3E%3D6.4-000000.svg)](https://symfony.com)
[![License](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)
[![Discord](https://img.shields.io/badge/Discord-Join-5865F2?logo=discord&logoColor=white)](https://discord.gg/9tPn2SB3)

Follow a request through your Symfony application, from the controller to a
database query, an outgoing HTTP call or a Messenger handler. The bundle adds
[OpenTelemetry][otel] spans to the Symfony services you already use. It can
also connect Monolog records to traces and export application metrics.

The bundle supports **PHP 8.1 or later** with **Symfony 6.4, 7.x or 8.x**.
You can trace requests in pure PHP. Optional packages and newer Symfony
releases may require a newer PHP version.

## Installation

Install the bundle and the OpenTelemetry Protocol (OTLP) exporter in your
Symfony application.

```console
$ composer require traceway/opentelemetry-symfony open-telemetry/exporter-otlp
```

The HTTP exporter needs a discoverable PSR-18 client and PSR-17 message
factories. If your application doesn't provide them, install Guzzle.

```console
$ composer require guzzlehttp/guzzle
```

If Symfony Flex offers to install the community recipe, accept it to register
the bundle. Non-interactive installs can skip community recipes. Check
`config/bundles.php` and add the bundle to the existing array if it's missing.

```php
// config/bundles.php
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

return [
    // ...
    OpenTelemetryBundle::class => ['all' => true],
];
```

## Quick Start

You'll need a Collector or a backend that accepts OTLP over HTTP. If you'd
like to try the bundle without setting one up, run the [local Grafana demo][demo].

### Configure the Exporter

The following example sends traces to a Collector listening on port 4318.
Replace `bookshop` with the name you want to search for in your backend.
Set `OTEL_SERVICE_NAME` explicitly if the recipe left `%project_name%` in
your environment file.

```dotenv
# .env.local
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_SERVICE_NAME=bookshop
OTEL_TRACES_EXPORTER=otlp
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
```

Use the Collector's base URL. The exporter appends `/v1/traces`. If your
application runs in a container, use the Collector's network hostname in
place of `127.0.0.1`.

### Verify Your First Trace

```console
$ php bin/console traceway:doctor
```

Check the service name, tracer provider and endpoint in the report. If
`symfony/http-client` is installed, the command sends an empty export to
test connectivity. Otherwise it skips that check. To verify a real trace,
open a page in your application and search for `bookshop` in your backend.

For example, visiting `/books/42` on a route defined as `/books/{id}` can
produce this trace when you use Doctrine DBAL and Twig.

```text
GET /books/{id}
├── SELECT books
└── twig.render book/show.html.twig
```

If the trace doesn't appear, follow the [troubleshooting guide][doctor].

## Choose What to Record

Tracing and Monolog correlation are enabled by default. Metrics and log
export are opt-in. You can exclude health checks from traces while still
measuring their response times.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        excluded_paths: ['/health', '/_profiler', '/_wdt']
    metrics:
        enabled: true
        http_server:
            enabled: true
```

Set `OTEL_METRICS_EXPORTER=otlp` and make sure your Collector accepts metrics
before enabling this example. Review [what leaves your application][privacy]
before recording additional data.

## Documentation

| I want to… | Start here |
| --- | --- |
| See which Symfony services are traced | [Instrumentation overview][docs] |
| Add a span around my own code | [Manual instrumentation][manual] |
| Configure traces, logs or the SDK | [Configuration reference][config] |
| Count events and measure latency | [Metrics][metrics] |
| Set up Grafana and Prometheus alerts | [Monitoring guide](docs/monitoring.md) |
| Send telemetry over native gRPC | [OTLP/gRPC setup and verification](docs/grpc.md) |
| Trace Redis, API Platform, Workflow, Security, RateLimiter or Notifier | [Optional Symfony integrations](docs/integrations.md) |
| Send trace context to AWS services | [AWS X-Ray][xray] |
| Deploy PHP-FPM or long-running workers | [Deployment][deploy] |
| Reduce overhead or export volume | [Performance][performance] |
| Check attribute names and coverage | [Semantic conventions][semconv] |
| Protect credentials, SQL and AI content | [Privacy controls](docs/privacy.md) |
| Filter baggage and AI content or spot repeated queries | [Baggage and diagnostics](docs/diagnostics.md) |
| Choose a receiver and deploy from CI | [Deployment examples](docs/deployment-examples.md) |
| Move from Worldia | [Migration guide](docs/migrating-from-worldia.md) |
| Check a deployment or send test traces, metrics and logs | [CLI diagnostics](docs/doctor.md) |
| Upgrade from 4.2.1 | [4.3 upgrade guide][upgrade] |
| Upgrade to 4.4 | [What's new and verification results](docs/4.4.md) |
| Try controller tracing and runtime switches in 4.5 | [4.5 guide and measurements](docs/4.5.md) |
| Profile a request or customize uploads | [Excimer and Pyroscope](docs/profiling.md) |

The documentation on this branch includes unreleased changes. If you use a
published version, select its Git tag or check the [release history][changes].

## Contributing

Read the [contribution guide][contribute] to run the tests or submit a patch.
You can ask questions on [Discord][discord]. Report suspected vulnerabilities
through the [private reporting process][security].

The bundle is available under the [MIT license][license].

[otel]: https://opentelemetry.io/docs/languages/php/
[demo]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/README.md#local-grafana-demo
[doctor]: docs/doctor.md
[privacy]: docs/configuration.md#what-leaves-your-application
[docs]: docs/index.md
[manual]: docs/index.md#manual-instrumentation
[config]: docs/configuration.md
[metrics]: docs/metrics.md
[xray]: docs/aws-xray.md
[deploy]: DEPLOYMENT.md
[performance]: docs/performance.md
[semconv]: docs/semantic-conventions.md
[upgrade]: docs/4.3.md
[changes]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/CHANGELOG.md
[contribute]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/CONTRIBUTING.md
[discord]: https://discord.gg/9tPn2SB3
[security]: SECURITY.md
[license]: LICENSE
