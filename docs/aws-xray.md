# Using AWS X-Ray

If a request crosses from your Symfony application into a service that
expects `X-Amzn-Trace-Id`, configure the X-Ray propagator. You can choose
the header format and the trace ID generator independently.

## Install the AWS Integration

```console
$ composer require open-telemetry/contrib-aws
```

Keep the [OTLP exporter][install] installed. Configure your Collector to
forward the received spans to AWS X-Ray. The following example assumes an
AWS Distro for OpenTelemetry Collector with its OTLP HTTP receiver enabled.

```dotenv
# .env.local
OTEL_PHP_AUTOLOAD_ENABLED=true
OTEL_SERVICE_NAME=bookshop
OTEL_TRACES_EXPORTER=otlp
OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318
OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf
```

For an OTLP endpoint on port 4317, check whether your Collector expects
[gRPC][grpc] and install the corresponding transport.

## Choose a Propagator

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        propagator: xray
        id_generator: xray
```

| `traces.propagator` | Headers | When to choose it |
| --- | --- | --- |
| `w3c` (default) | `traceparent` and `tracestate` with the standard SDK setup | Your services use W3C Trace Context. |
| `xray` | `X-Amzn-Trace-Id` | Your services expect the AWS header. |
| `w3c+xray` | Both formats, plus W3C baggage | Your services use different formats during a migration. |

The bundle uses the global propagator for incoming requests, outgoing
HTTP calls and Messenger context. Review [outbound propagation][clients]
before sending baggage to other hosts.

## Choose an ID Generator

The default generator creates random trace IDs. With `id_generator: xray`,
the first eight hexadecimal characters of a new trace ID encode the root
span's Unix timestamp. Continuing an existing trace preserves its ID.

This option builds a tracer provider using the SDK's exporter, sampler and
processor configuration. If you already create your own provider or use
`OTEL_CONFIG_FILE`, decide which configuration should own that provider.
To change only the headers, leave `id_generator` at its default.

## Verify the Connection

Run [`traceway:doctor`][doctor], then make a request that calls a downstream
service. Check that the downstream service receives the expected header and
that both operations belong to the same trace in your backend.

[install]: ../README.md#installation
[grpc]: configuration.md#grpc-transport
[clients]: configuration.md#outgoing-http-beyond-symfony-httpclient
[doctor]: doctor.md
