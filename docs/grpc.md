# Export Telemetry over OTLP/gRPC

Use OTLP/gRPC when your Collector or backend has a gRPC receiver. The PHP
SDK needs the native [gRPC extension][grpc] and two Composer packages.
Install the extension in each PHP runtime that exports telemetry, including
PHP-FPM and workers. Check the CLI installation with the first command.

```console
$ php --ri grpc
$ composer require open-telemetry/exporter-otlp open-telemetry/transport-grpc
```

## Configure the Exporter

For an existing SDK setup, set the protocol and gRPC endpoint before
Composer loads. Replace the sample host with your receiver.

```dotenv
OTEL_EXPORTER_OTLP_PROTOCOL=grpc
OTEL_EXPORTER_OTLP_ENDPOINT=https://collector.example.org:4317
OTEL_EXPORTER_OTLP_TIMEOUT=1000
```

Port 4317 is the conventional OTLP/gRPC port. The SDK supplies the gRPC
method for each signal, so leave the HTTP paths such as `/v1/traces`
off this endpoint. The timeout is in milliseconds. Adjust it for your
receiver and review signal-specific overrides if only one signal fails.

Restart long-running PHP processes and check the runtime that has the
same configuration as the application.

```console
$ php bin/console traceway:doctor --only=grpc_transport,otlp_endpoint_reachable -v
```

The doctor checks the extension, transport package and TCP connection.
A reachable port alone cannot verify TLS, credentials or successful export.
Send an instrumented request and look for it in your backend.
`traceway:test-export` and the bundle's outage cooldown apply to OTLP/HTTP.
See the [PHP exporter guide][exporters] for SDK setup and the
[OTLP exporter specification][otlp] for TLS and per-signal options.

## Run the Native Integration Test

From the repository root, run the same command as the [gRPC workflow][ci].
You need Bash and Docker with Linux containers. Docker builds the PHP
fixture and installs its Composer dependencies inside the image.

```console
$ bash e2e/grpc/run.sh
```

The test starts a disposable OpenTelemetry Collector with a single gRPC
receiver on `127.0.0.1:4317`. The PHP containers share the Collector's
isolated loopback interface. The test publishes no host ports and reads
no application credentials. The local fixture uses plaintext within this
network. The image build needs network access for packages and images.

Two requests pass through the same Symfony kernel. One reservation
succeeds and the other throws an exception that the controller converts to
HTTP 503. The test reads the Collector's output and checks the following.

* Both incoming W3C trace contexts survive. Each server span has one child
  span. The failed request records an error on both spans and one exception
  event on the child.
* Each Monolog record references the corresponding child span.
* Each HTTP duration histogram records one request for the route and status
  code. The exemplar points to the server span.

The runner repeats both requests against a closed loopback port. The doctor
must report a connection error, the SDK must report an export failure and
the application must still return the expected bodies and HTTP statuses.

Each container has a limit of one CPU and 256 MiB. Each PHP process has a
30-second deadline. The runner removes the containers, test image tag and
temporary output on exit. Docker can retain its normal build cache.

This test covers native gRPC delivery to a local Collector. Verify TLS,
authentication and downstream storage in your deployment.

[grpc]: https://grpc.io/docs/languages/php/quickstart/
[exporters]: https://opentelemetry.io/docs/languages/php/exporters/
[otlp]: https://opentelemetry.io/docs/specs/otel/protocol/exporter/
[ci]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/.github/workflows/grpc.yml
