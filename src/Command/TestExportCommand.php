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
use Traceway\OpenTelemetryBundle\Command\Support\ExportSignal;

/** @phpstan-type Probe array{signal: ExportSignal, protocol: string, contentType: string, endpoint: string, options: array<string, mixed>} */
#[AsCommand(name: 'traceway:test-export', description: 'Send synthetic traces, metrics or logs to OTLP/HTTP receivers')]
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
            ->addOption('signal', null, InputOption::VALUE_REQUIRED, 'Select traces, metrics, logs or all', 'traces')
            ->addOption('skip-network', null, InputOption::VALUE_NONE, 'Prepare requests without sending them')
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Per-request timeout in seconds (up to 30)', '1')
            ->setHelp('Sends one record per selected signal. With --signal=all the log and metric exemplar reference the synthetic span. A receiver acknowledgement confirms ingestion at that hop only.');
    }

    protected function report(InputInterface $input): array
    {
        $timeout = filter_var($input->getOption('timeout'), \FILTER_VALIDATE_FLOAT);
        if (false === $timeout || $timeout <= 0 || $timeout > 30) {
            return [self::INVALID, 'Use a positive --timeout of at most 30 seconds.', []];
        }
        $choice = $input->getOption('signal');
        $selected = \is_string($choice) ? ExportSignal::tryFrom($choice) : null;
        if (null === $selected && 'all' !== $choice) {
            return [self::INVALID, 'Use --signal=traces, metrics, logs or all.', []];
        }
        if ($this->env->has('OTEL_CONFIG_FILE')) {
            return [self::FAILURE, 'This probe cannot resolve destinations from OTEL_CONFIG_FILE.', []];
        }
        if (!$this->enabled || 'true' === strtolower($this->env->get('OTEL_SDK_DISABLED') ?? '')) {
            return [self::FAILURE, 'Traceway or the SDK is disabled. No telemetry was sent.', []];
        }
        if (null === $this->httpClient && !class_exists(HttpClient::class)) {
            return [self::FAILURE, 'Install symfony/http-client to send the probe.', []];
        }

        // Validate the entire selection before contacting even the first receiver.
        $trace = new SyntheticTrace(null === $selected);
        $probes = [];
        foreach (null === $selected ? ExportSignal::cases() : [$selected] as $signal) {
            $probe = $this->prepare($signal, $trace, $timeout);
            if (\is_string($probe)) {
                return [self::FAILURE, $probe.' No telemetry was sent.', ['signal' => $signal->value]];
            }
            $probes[] = $probe;
        }

        $skip = (bool) $input->getOption('skip-network');
        $details = ['skipped' => $skip];
        $result = self::SUCCESS;
        foreach ($probes as $probe) {
            $signal = $probe['signal'];
            [$code, $message, $values] = $skip
                ? [self::SUCCESS, 'Prepared the OTLP request. No '.$signal->record().' was sent.', ['protocol' => $probe['protocol'], 'skipped' => true]]
                : $this->send($probe, $trace);
            if (null !== $selected) {
                return [$code, $message, $values];
            }
            $result = max($result, $code);
            $details[$signal->value.'.status'] = $skip ? 'skipped' : (self::SUCCESS === $code ? 'accepted' : 'failed');
            $details[$signal->value.'.message'] = $message;
            foreach ($values as $key => $value) {
                if ('skipped' !== $key) {
                    $details[$signal->value.'.'.$key] = $value;
                }
            }
        }

        return [$result, match (true) {
            $skip => 'Prepared three OTLP requests. No telemetry was sent.',
            self::SUCCESS === $result => 'All three receivers acknowledged the probes.',
            default => 'At least one probe failed. Check the results for each signal.',
        }, $details];
    }

    /** @return Probe|string A prepared request or a safe validation message. */
    private function prepare(ExportSignal $signal, SyntheticTrace $trace, float $timeout): array|string
    {
        $exporter = 'OTEL_'.strtoupper($signal->value).'_EXPORTER';
        if ('otlp' !== strtolower(trim($this->env->get($exporter) ?? 'otlp'))) {
            return 'This probe requires '.$exporter.'=otlp.';
        }

        $protocol = strtolower($this->env->get($signal->option('PROTOCOL')) ?? $this->env->get('OTEL_EXPORTER_OTLP_PROTOCOL') ?? Defaults::OTEL_EXPORTER_OTLP_PROTOCOL);
        if (!\in_array($protocol, ['http/json', 'http/protobuf'], true)) {
            return 'This probe supports http/json and http/protobuf only.';
        }

        $json = 'http/json' === $protocol;
        if (!$json && !class_exists(ExportTraceServiceRequest::class)) {
            return 'Install open-telemetry/exporter-otlp for HTTP/protobuf.';
        }

        $endpoint = TraceHttpProbe::endpoint($this->env, $signal);
        $url = parse_url($endpoint);
        if (!isset($url['host']) || !\in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true) || preg_match('/[\x00-\x20\x7f]/', $endpoint)) {
            return 'Check the OTLP/HTTP endpoint URL.';
        }

        $contentType = $json ? 'application/json' : 'application/x-protobuf';
        try {
            $options = TraceHttpProbe::options($this->env, $trace->encode($json, $signal), $contentType, $timeout, $signal);
        } catch (\Throwable) {
            return 'Cannot prepare the request. Check OTLP headers and serialization dependencies.';
        }

        return ['signal' => $signal, 'protocol' => $protocol, 'contentType' => $contentType, 'endpoint' => $endpoint, 'options' => $options];
    }

    /**
     * @param Probe $probe
     *
     * @return array{int, string, array<string, scalar|null>}
     */
    private function send(array $probe, SyntheticTrace $trace): array
    {
        $signal = $probe['signal'];
        $details = ['protocol' => $probe['protocol']];
        try {
            // A standalone client avoids the application's tracing decorators, retries and default headers.
            $client = $this->httpClient ?? HttpClient::create();
            $response = $client->request('POST', $probe['endpoint'], $probe['options'] + ['buffer' => false]);
            $details['http_status'] = $response->getStatusCode();
            if (200 !== $details['http_status']) {
                $response->cancel();
                $hint = match ($details['http_status']) {
                    401, 403 => 'Check the receiver credentials.',
                    404, 405 => 'Check the signal endpoint and path.',
                    415 => 'Check the OTLP transport protocol.',
                    429, 503 => 'Check the receiver capacity and retry later.',
                    default => 'The OTLP receiver did not acknowledge the export.',
                };

                return [self::FAILURE, $hint, $details];
            }

            $type = $response->getHeaders(false)['content-type'][0] ?? '';
            if ($probe['contentType'] !== strtolower(trim(explode(';', $type, 2)[0]))) {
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
            [$accepted, $warning] = SyntheticTrace::acknowledgement($body, 'http/json' === $probe['protocol'], $signal);
        } catch (\Throwable) {
            // Transport and decoder exceptions can include credentials, URLs and the response body.
            return [self::FAILURE, 'Cannot confirm the export. Check connectivity, TLS and the OTLP response.', $details];
        }

        if (!$accepted) {
            return [self::FAILURE, 'The OTLP receiver rejected the synthetic '.$signal->record().'.', $details];
        }

        $details += match ($signal) {
            ExportSignal::Traces => ['trace_id' => $trace->traceId()],
            ExportSignal::Metrics => ['metric_name' => SyntheticTrace::METRIC],
            ExportSignal::Logs => ['log_body' => SyntheticTrace::LOG],
        };
        $details['warning'] = $warning;

        return [self::SUCCESS, 'The receiver accepted the '.$signal->record().($warning ? ' with a warning.' : '.'), $details];
    }
}
