<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'traceway:setup', description: 'Preview a Symfony and OTLP configuration without writing files')]
final class SetupCommand extends DiagnosticCommand
{
    private const BACKENDS = [
        'collector' => 'Enable the OTLP/HTTP receiver and a pipeline for each signal in your Collector.',
        'jaeger' => 'Enable the Jaeger OTLP/HTTP receiver for traces.',
        'tempo' => 'Enable the Tempo distributor OTLP/HTTP receiver for traces.',
        'datadog' => 'Enable the local Datadog Agent OTLP/HTTP receiver. Enable OTLP log ingestion separately when exporting logs.',
        'grafana-cloud' => 'Use the OTLP gateway URL and authorization header from your Grafana Cloud stack.',
        'elastic' => 'Use the managed OTLP endpoint and API key from Elastic Cloud.',
        'honeycomb' => 'Use the regional Honeycomb endpoint and the x-honeycomb-team header. Supply the metrics dataset when exporting metrics.',
        'new-relic' => 'Use the regional New Relic OTLP endpoint and the api-key header.',
    ];

    private const LOCAL = ['collector', 'jaeger', 'tempo', 'datadog'];
    private const TRACES_ONLY = ['jaeger', 'tempo'];

    protected function configure(): void
    {
        parent::configure();
        $this
            ->addOption('backend', null, InputOption::VALUE_REQUIRED, 'Destination (default collector). Choose from '.implode(', ', array_keys(self::BACKENDS)))
            ->addOption('service', null, InputOption::VALUE_REQUIRED, 'Service name, for example checkout-api (default app)')
            ->addOption('signals', null, InputOption::VALUE_REQUIRED, 'Enable traces or all three signals (default traces)')
            ->setHelp('Print installation, environment and Symfony settings for review. Use --no-interaction for defaults or --format=json for automation. Never enter credentials here.');
    }

    protected function interact(InputInterface $input, OutputInterface $output): void
    {
        if ('text' !== $input->getOption('format')) {
            return;
        }

        $io = new SymfonyStyle($input, $output);
        $io->text('Preview only. Keep endpoints and credentials in your deployment configuration.');
        if (null === $input->getOption('backend')) {
            $input->setOption('backend', $io->choice('Where will you send telemetry?', array_keys(self::BACKENDS), 'collector'));
        }
        if (null === $input->getOption('service')) {
            $input->setOption('service', $io->ask('What is the service name?', 'app'));
        }
        if (null === $input->getOption('signals') && !\in_array($input->getOption('backend'), self::TRACES_ONLY, true)) {
            $input->setOption('signals', $io->choice('Which signals do you need?', ['traces', 'all'], 'traces'));
        }
    }

    protected function report(InputInterface $input): array
    {
        $backend = $input->getOption('backend') ?? 'collector';
        $service = $input->getOption('service') ?? 'app';
        $signals = $input->getOption('signals') ?? 'traces';
        if (!\is_string($backend) || !isset(self::BACKENDS[$backend])) {
            return [self::INVALID, 'Choose a supported --backend from the command help.', []];
        }
        if (!\is_string($service) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,62}\z/', $service)) {
            return [self::INVALID, 'Use a service name of 1 to 63 letters, digits, dots, underscores or hyphens. Start with a letter or digit.', []];
        }
        if (!\in_array($signals, ['traces', 'all'], true) || ('all' === $signals && \in_array($backend, self::TRACES_ONLY, true))) {
            return [self::INVALID, 'Use --signals=traces or --signals=all. Jaeger and Tempo accept traces only.', []];
        }

        $all = 'all' === $signals;
        $local = \in_array($backend, self::LOCAL, true);
        $environment = [
            'OTEL_PHP_AUTOLOAD_ENABLED=true',
            'OTEL_SERVICE_NAME='.$service,
            'OTEL_TRACES_EXPORTER=otlp',
            'OTEL_METRICS_EXPORTER='.($all ? 'otlp' : 'none'),
            'OTEL_LOGS_EXPORTER='.($all ? 'otlp' : 'none'),
            'OTEL_EXPORTER_OTLP_PROTOCOL=http/protobuf',
        ];
        if ($local) {
            $environment[] = 'OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318';
            $environment[] = 'OTEL_EXPORTER_OTLP_TIMEOUT=1000';
        }

        $bundle = "open_telemetry:\n    traces:\n        enabled: true";
        if ($all) {
            $bundle .= "\n    metrics:\n        enabled: true\n        http_server: true\n    logs:\n        export:\n            enabled: true";
        }

        return [self::SUCCESS, 'Setup preview. No files were written.', [
            'backend' => $backend,
            'signals' => $signals,
            'install' => 'composer require open-telemetry/exporter-otlp symfony/http-client nyholm/psr7'.($all ? ' symfony/monolog-bundle' : ''),
            'environment' => implode("\n", $environment),
            'configuration' => $bundle,
            'destination' => self::BACKENDS[$backend].($local
                ? ' Change the loopback address if your receiver runs on another host.'
                : ' Inject OTEL_EXPORTER_OTLP_ENDPOINT and OTEL_EXPORTER_OTLP_HEADERS through your deployment secret manager before starting PHP.'),
            'verify' => 'php bin/console traceway:doctor --skip-network',
        ]];
    }

    protected function renderText(OutputInterface $output, string $message, array $details): void
    {
        $output->writeln($message, OutputInterface::OUTPUT_RAW);
        if ([] === $details) {
            return;
        }
        foreach (['install' => 'Install the exporter', 'destination' => 'Configure the receiver', 'environment' => 'PHP process environment', 'configuration' => 'config/packages/open_telemetry.yaml', 'verify' => 'Check the local configuration'] as $key => $label) {
            $output->writeln("\n".$label."\n".$details[$key], OutputInterface::OUTPUT_RAW);
        }
    }
}
