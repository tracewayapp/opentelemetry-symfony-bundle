<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Connectivity;

use OpenTelemetry\SDK\Common\Configuration\Parser\MapParser;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\NetworkCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\SdkEnvironmentCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class OtlpEndpointReachabilityCheck implements NetworkCheckInterface, SdkEnvironmentCheckInterface
{
    public function __construct(
        private readonly ?HttpClientInterface $httpClient = null,
    ) {
    }

    public function name(): string
    {
        return 'otlp_endpoint_reachable';
    }

    public function label(): string
    {
        return 'OTLP endpoint is reachable';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Connectivity;
    }

    public function run(CheckContext $context): CheckResult
    {
        $exporter = $context->env->get('OTEL_TRACES_EXPORTER') ?? 'otlp';
        if ('otlp' !== $exporter) {
            return CheckResult::skipped(
                $this->name(),
                \sprintf('OTEL_TRACES_EXPORTER is %s, not otlp', $exporter),
            );
        }

        $protocol = $context->traceProtocol() ?? 'http/protobuf';
        if ('grpc' !== $protocol && null === $this->httpClient && !class_exists(HttpClient::class)) {
            return CheckResult::skipped(
                $this->name(),
                'symfony/http-client not installed; cannot probe reachability',
            );
        }

        $specificEndpoint = $context->env->get('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT');
        $endpoint = $specificEndpoint
            ?? $context->env->get('OTEL_EXPORTER_OTLP_ENDPOINT')
            ?? ('grpc' === $protocol ? 'http://localhost:4317' : 'http://localhost:4318');

        // gRPC servers reject HTTP/1.1, so an HTTP probe would report a healthy collector as down.
        if ('grpc' === $protocol) {
            return $this->probeTcp($endpoint, $context->networkTimeoutSeconds);
        }

        // As the exporter does it: the signal's own endpoint is complete, the generic one gets the path of the signal.
        $probeUrl = $specificEndpoint ?? rtrim(substr($endpoint, 0, strcspn($endpoint, '?#')), '/').'/v1/traces';
        try {
            $headers = $this->configuredHeaders($context);
        } catch (\InvalidArgumentException) {
            return CheckResult::error(
                $this->name(),
                'Invalid OTLP trace headers. The probe was skipped.',
                'Check OTEL_EXPORTER_OTLP_TRACES_HEADERS or OTEL_EXPORTER_OTLP_HEADERS for comma-separated name=value pairs.',
            );
        }

        $client = $this->httpClient ?? HttpClient::create([
            'timeout' => $context->networkTimeoutSeconds,
            'max_duration' => $context->networkTimeoutSeconds,
        ]);

        $started = microtime(true);
        try {
            // An export without spans: valid, stored by nobody, and answered as a real one would be.
            $isJson = 'http/json' === $protocol;
            $response = $client->request('POST', $probeUrl, [
                'headers' => ['Content-Type' => $isJson ? 'application/json' : 'application/x-protobuf'] + $headers,
                'body' => $isJson ? '{"resourceSpans":[]}' : '',
                'timeout' => $context->networkTimeoutSeconds,
                'max_duration' => $context->networkTimeoutSeconds,
                'max_redirects' => 0,
            ]);
            $statusCode = $response->getStatusCode();
            $elapsed = (int) round((microtime(true) - $started) * 1000);

            return $this->interpret($statusCode, $elapsed, $endpoint, $probeUrl);
        } catch (TransportExceptionInterface $e) {
            return CheckResult::error(
                $this->name(),
                \sprintf('OTLP endpoint unreachable: %s', $e->getMessage()),
                'Verify OTEL_EXPORTER_OTLP_ENDPOINT is correct, the collector is running, and any firewall/proxy allows the connection. Use --skip-network to silence this check (e.g. in CI without backend access).',
                [
                    'endpoint' => $endpoint,
                    'probe_url' => $probeUrl,
                    'error' => $e->getMessage(),
                ],
            );
        }
    }

    private function interpret(int $statusCode, int $elapsed, string $endpoint, string $probeUrl): CheckResult
    {
        $details = ['endpoint' => $endpoint, 'probe_url' => $probeUrl, 'status_code' => $statusCode, 'elapsed_ms' => $elapsed];

        if ($statusCode >= 200 && $statusCode < 300) {
            return CheckResult::ok($this->name(), \sprintf('OTLP endpoint accepts exports (HTTP %d, %dms)', $statusCode, $elapsed), $details);
        }

        $message = \sprintf('OTLP endpoint answered HTTP %d', $statusCode);

        return match (true) {
            401 === $statusCode, 403 === $statusCode => CheckResult::error($this->name(), $message.' — exports are refused', 'Check the credentials in OTEL_EXPORTER_OTLP_HEADERS (or open_telemetry.sdk.exporter_otlp_headers).', $details),
            404 === $statusCode, 405 === $statusCode => CheckResult::error($this->name(), \sprintf('%s — no OTLP receiver at %s', $message, $probeUrl), 'OTEL_EXPORTER_OTLP_ENDPOINT is the base URL, to which the SDK adds /v1/traces; OTEL_EXPORTER_OTLP_TRACES_ENDPOINT is used as it is.', $details),
            415 === $statusCode => CheckResult::error($this->name(), $message.' — the protocol is not supported', 'Try another OTEL_EXPORTER_OTLP_PROTOCOL: http/protobuf or http/json.', $details),
            $statusCode >= 300 && $statusCode < 400 => CheckResult::error($this->name(), $message.' — the SDK does not follow redirects', 'Point OTEL_EXPORTER_OTLP_ENDPOINT at the final URL.', $details),
            default => CheckResult::warning($this->name(), $message.' to an empty export', 'The endpoint is reachable, but real exports may fail as well. Check the logs of the collector or backend.', $details),
        };
    }

    /** @return array<string, string> */
    private function configuredHeaders(CheckContext $context): array
    {
        $configured = $context->env->get('OTEL_EXPORTER_OTLP_TRACES_HEADERS') ?? $context->env->get('OTEL_EXPORTER_OTLP_HEADERS') ?? '';

        /** @var array<string, string> $headers */
        $headers = MapParser::parse($configured);

        return array_map(rawurldecode(...), $headers);
    }

    private function probeTcp(string $endpoint, float $timeoutSeconds): CheckResult
    {
        $parsed = parse_url(str_contains($endpoint, '://') ? $endpoint : 'tcp://'.$endpoint);
        $host = \is_array($parsed) ? ($parsed['host'] ?? null) : null;

        if (!\is_array($parsed) || null === $host) {
            return CheckResult::error(
                $this->name(),
                \sprintf('Cannot parse gRPC endpoint "%s" for a TCP probe.', $endpoint),
                'Set OTEL_EXPORTER_OTLP_ENDPOINT to host:port (e.g. collector:4317) for the grpc protocol.',
                ['endpoint' => $endpoint],
            );
        }

        $port = isset($parsed['port']) ? (int) $parsed['port'] : 4317;

        $started = microtime(true);
        $errno = 0;
        $error = '';
        $socket = @stream_socket_client(\sprintf('tcp://%s:%d', $host, $port), $errno, $error, $timeoutSeconds);
        $elapsed = (int) round((microtime(true) - $started) * 1000);

        if (false === $socket) {
            return CheckResult::error(
                $this->name(),
                \sprintf('OTLP gRPC endpoint unreachable: %s (errno %d)', '' !== $error ? $error : 'connection failed', $errno),
                'Verify OTEL_EXPORTER_OTLP_ENDPOINT is correct, the collector is running, and any firewall/proxy allows the connection. Use --skip-network to silence this check (e.g. in CI without backend access).',
                ['endpoint' => $endpoint, 'host' => $host, 'port' => $port, 'error' => $error],
            );
        }

        fclose($socket);

        return CheckResult::ok(
            $this->name(),
            \sprintf('OTLP gRPC endpoint reachable (TCP %s:%d, %dms)', $host, $port, $elapsed),
            ['endpoint' => $endpoint, 'host' => $host, 'port' => $port, 'elapsed_ms' => $elapsed],
        );
    }
}
