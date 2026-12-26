<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command;

use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;
use OpenTelemetry\SDK\Common\Configuration\Defaults;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\EnvReaderInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\SyntheticTrace;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\TraceHttpProbe;

#[AsCommand(name: 'traceway:test-export', description: 'Send one synthetic span to the OTLP/HTTP trace receiver')]
final class TestExportCommand extends DiagnosticCommand
{
    public function __construct(
        private readonly EnvReaderInterface $env,
        private readonly ?HttpClientInterface $httpClient = null,
        private readonly bool $enabled = true,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('skip-network', null, InputOption::VALUE_NONE, 'Prepare the request without sending it')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Request timeout in seconds (up to 30)', '1');
    }

    protected function report(InputInterface $input): array
    {
        $timeout = filter_var($input->getOption('timeout'), \FILTER_VALIDATE_FLOAT);
        if (false === $timeout || $timeout <= 0 || $timeout > 30) {
            return [self::INVALID, 'Use a positive --timeout of at most 30 seconds.', []];
        }

        if ($this->env->has('OTEL_CONFIG_FILE')) {
            return [self::FAILURE, 'This probe cannot resolve the trace destination from OTEL_CONFIG_FILE.', []];
        }
        if (!$this->enabled || 'true' === strtolower($this->env->get('OTEL_SDK_DISABLED') ?? '')) {
            return [self::FAILURE, 'Traceway or the SDK is disabled. No span was sent.', []];
        }
        if ('otlp' !== strtolower(trim($this->env->get('OTEL_TRACES_EXPORTER') ?? 'otlp'))) {
            return [self::FAILURE, 'This probe requires OTEL_TRACES_EXPORTER=otlp.', []];
        }

        $protocol = strtolower($this->env->get('OTEL_EXPORTER_OTLP_TRACES_PROTOCOL') ?? $this->env->get('OTEL_EXPORTER_OTLP_PROTOCOL') ?? Defaults::OTEL_EXPORTER_OTLP_PROTOCOL);
        if (!\in_array($protocol, ['http/json', 'http/protobuf'], true)) {
            return [self::FAILURE, 'This probe supports http/json and http/protobuf only.', []];
        }

        $json = 'http/json' === $protocol;
        if (!$json && !class_exists(ExportTraceServiceRequest::class)) {
            return [self::FAILURE, 'Install open-telemetry/exporter-otlp for HTTP/protobuf.', []];
        }
        if (null === $this->httpClient && !class_exists(HttpClient::class)) {
            return [self::FAILURE, 'Install symfony/http-client to send the probe.', []];
        }

        $endpoint = TraceHttpProbe::endpoint($this->env);
        $url = parse_url($endpoint);
        if (!isset($url['host']) || !\in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true) || preg_match('/[\x00-\x20\x7f]/', $endpoint)) {
            return [self::FAILURE, 'Check the OTLP/HTTP trace endpoint URL.', []];
        }

        $contentType = $json ? 'application/json' : 'application/x-protobuf';
        try {
            $trace = new SyntheticTrace();
            $options = TraceHttpProbe::options($this->env, $trace->encode($json), $contentType, $timeout);
        } catch (\Throwable) {
            return [self::FAILURE, 'Cannot prepare the request. Check OTLP headers and serialization dependencies.', []];
        }

        $details = ['protocol' => $protocol];
        if ($input->getOption('skip-network')) {
            return [self::SUCCESS, 'Prepared the OTLP request. No span was sent.', $details + ['skipped' => true]];
        }

        try {
            // A standalone client avoids the application's tracing decorators, retries and default headers.
            $client = $this->httpClient ?? HttpClient::create();
            $response = $client->request('POST', $endpoint, $options + ['buffer' => false]);
            $details['http_status'] = $response->getStatusCode();
            if (200 !== $details['http_status']) {
                $response->cancel();

                return [self::FAILURE, 'The OTLP receiver did not acknowledge the export.', $details];
            }

            $type = $response->getHeaders(false)['content-type'][0] ?? '';
            if ($contentType !== strtolower(trim(explode(';', $type, 2)[0]))) {
                $response->cancel();

                return [self::FAILURE, 'Unexpected OTLP response content type.', $details];
            }

            $body = '';
            foreach ($client->stream($response) as $chunk) {
                $body .= $chunk->getContent();
                if (\strlen($body) > 65536) {
                    $response->cancel();

                    return [self::FAILURE, 'The OTLP response exceeds 64 KiB.', $details];
                }
            }
            [$accepted, $warning] = SyntheticTrace::acknowledgement($body, $json);
        } catch (\Throwable) {
            // Transport and decoder exceptions can include credentials, URLs and the response body.
            return [self::FAILURE, 'Cannot confirm the export. Check connectivity, TLS and the OTLP response.', $details];
        }

        if (!$accepted) {
            return [self::FAILURE, 'The OTLP receiver rejected the synthetic span.', $details];
        }

        return [self::SUCCESS, $warning ? 'The receiver accepted the span with a warning.' : 'The receiver accepted the span.', $details + ['trace_id' => $trace->traceId(), 'warning' => $warning]];
    }
}
