# Deploy to an OTLP Receiver

Choose a destination before you enable the SDK. For a Collector in the
same pod as PHP-FPM, preview all three signals with the following command.

```console
$ php bin/console traceway:setup --no-interaction --backend=collector --service=checkout-api --signals=all
```

The command prints a recipe for review. Install the suggested packages,
merge the Symfony settings into `config/packages/open_telemetry.yaml` and
set the environment variables before Composer loads. If you already
configure the SDK elsewhere, keep one source of configuration.

## Choose a Destination

The profiles use OTLP/HTTP with Protobuf. For [gRPC][grpc], use the
corresponding gRPC receiver and transport instead.

| `--backend` | Receiver setup |
| --- | --- |
| `collector` | Enable the [Collector OTLP receiver][collector] and configure a pipeline for each selected signal. Use loopback only when the application shares its network with the Collector. |
| `jaeger` | Use [Jaeger's trace receiver][jaeger] with `--signals=traces`. |
| `tempo` | Enable the [Tempo distributor's OTLP/HTTP receiver][tempo] and choose `--signals=traces`. |
| `datadog` | Enable [OTLP ingestion on the Datadog Agent][datadog]. If you select all signals, check that the Agent accepts OTLP logs too. |
| `grafana-cloud` | Copy the OTLP gateway URL and authorization header from [your Grafana Cloud stack][grafana]. |
| `elastic` | Use the [Elastic Cloud Managed OTLP Endpoint][elastic] and its API key. |
| `honeycomb` | Use the [regional endpoint and ingest key][honeycomb]. Supply the required dataset header for metrics. |
| `new-relic` | Use the [regional New Relic OTLP endpoint][newrelic] and an `api-key` header. |

For hosted services, the preview omits endpoint and header values. Inject
`OTEL_EXPORTER_OTLP_ENDPOINT` and `OTEL_EXPORTER_OTLP_HEADERS` at deployment.
Use the base URL from your provider, including its required path prefix.
The SDK adds `/v1/traces`, `/v1/metrics` and `/v1/logs` to the base URL.

### Send Signals to Different Receivers

For example, send traces to a dedicated receiver and keep logs and metrics
on a shared Collector.

```dotenv
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
OTEL_EXPORTER_OTLP_ENDPOINT=https://collector.example.org
OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=https://traces.example.org/v1/traces
OTEL_EXPORTER_OTLP_TIMEOUT=1000
OTEL_EXPORTER_OTLP_TRACES_TIMEOUT=750
```

A signal-specific endpoint is the **complete URL**. A signal-specific
header list replaces the shared list for that signal. Use separate
`OTEL_EXPORTER_OTLP_TRACES_HEADERS`, `OTEL_EXPORTER_OTLP_METRICS_HEADERS`
and `OTEL_EXPORTER_OTLP_LOGS_HEADERS` secrets when receivers use different
credentials. Otherwise a shared credential can reach every receiver.
Follow the [OTLP header encoding rules][otlp]. Keep values out of command
arguments, build logs and committed environment files.

### Inject Settings into a Kubernetes Deployment

This example assumes your secret manager has already created
`checkout-otlp` with the keys `endpoint` and `headers`. Add the entries
to the PHP container's environment alongside the setup preview's service
and exporter settings.

```yaml
env:
  - name: OTEL_EXPORTER_OTLP_ENDPOINT
    valueFrom:
      secretKeyRef:
        name: checkout-otlp
        key: endpoint
  - name: OTEL_EXPORTER_OTLP_HEADERS
    valueFrom:
      secretKeyRef:
        name: checkout-otlp
        key: headers
```

Restart the web and worker processes after a change. Check that
[PHP-FPM][fpm] passes the settings to request workers as well as the CLI.

## Check a Build without Contacting the Receiver

Run the following steps inside the built application with test settings.
The preview and local trace use no receiver. The dry run prepares all three
requests and requires the OTLP exporter packages and Symfony HTTP client.

```bash
set -eu
export APP_ENV=prod APP_DEBUG=0
export OTEL_SERVICE_NAME=checkout-ci
export OTEL_TRACES_EXPORTER=otlp OTEL_METRICS_EXPORTER=otlp OTEL_LOGS_EXPORTER=otlp
export OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
export OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318

php bin/console traceway:setup -n --signals=all --service=checkout-ci --format=json
php bin/console traceway:debug:trace --error --format=json
php bin/console traceway:test-export --signal=all --skip-network --format=json
php bin/console traceway:doctor --production --skip-network --only=production_runtime,service_name,otlp_endpoint_configured
```

These checks cover the selected commands. A Symfony application can run
its own startup and shutdown listeners. Use an isolated CI job with outbound
network access disabled if the entire process must run offline.

## Verify a Deployment

In staging, run the full [production checks][doctor] and send a synthetic
probe only to the intended destination.

```console
$ APP_ENV=prod APP_DEBUG=0 php bin/console traceway:doctor --production -v
$ APP_ENV=prod APP_DEBUG=0 php bin/console traceway:test-export --signal=all --timeout=2
```

For a traces-only deployment, omit `--signal=all`. Search for the reported
trace ID under `traceway-test`. Check the linked log and metric exemplar
when your backend retains them. Then exercise an application route to
confirm the deployed sampler, instrumentation and export pipeline.

[grpc]: grpc.md
[doctor]: doctor.md#check-a-production-deployment
[fpm]: ../DEPLOYMENT.md#php-fpm
[collector]: https://opentelemetry.io/docs/collector/configuration/
[otlp]: https://opentelemetry.io/docs/specs/otel/protocol/exporter/#specifying-headers-via-environment-variables
[jaeger]: https://www.jaegertracing.io/docs/latest/architecture/apis/
[tempo]: https://grafana.com/docs/tempo/latest/reference-tempo-architecture/components/distributor/
[datadog]: https://docs.datadoghq.com/opentelemetry/setup/otlp_ingest_in_the_agent/
[grafana]: https://grafana.com/docs/grafana-cloud/send-data/otlp/send-data-otlp/
[elastic]: https://www.elastic.co/docs/reference/managed-inputs/managed-otlp-endpoint
[honeycomb]: https://docs.honeycomb.io/send-data/otlp-application
[newrelic]: https://docs.newrelic.com/docs/opentelemetry/best-practices/opentelemetry-otlp/
