<?php

declare(strict_types=1);

// SDK env must be set before Composer's autoload runs the SDK's _autoload.php.
$env = [
    'OTEL_PHP_AUTOLOAD_ENABLED' => 'true',
    'OTEL_SERVICE_NAME' => 'e2e-app',
    'OTEL_TRACES_EXPORTER' => 'otlp',
    'OTEL_METRICS_EXPORTER' => 'none',
    'OTEL_LOGS_EXPORTER' => 'none',
    'OTEL_EXPORTER_OTLP_PROTOCOL' => 'http/json',
    'OTEL_EXPORTER_OTLP_ENDPOINT' => 'http://127.0.0.1:4318',
];
foreach ($env as $name => $value) {
    // failures.php runs this scenario with other values.
    $value = false !== getenv($name) ? getenv($name) : $value;
    $_SERVER[$name] = $_ENV[$name] = $value;
    putenv($name.'='.$value);
}

require __DIR__.'/vendor/autoload.php';

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\E2E\E2EKernel;

$kernel = new E2EKernel(getenv('E2E_KERNEL_ENV') ?: 'prod', false);

if ('--probe' === ($argv[1] ?? null)) {
    $app = new Application($kernel);
    $app->setAutoExit(false);
    $run = static function (string $command, array $options = []) use ($app): array {
        $input = new ArrayInput(['command' => $command, '--format' => 'json'] + $options);
        $input->setInteractive(false);
        $output = new BufferedOutput();
        $exit = $app->run($input, $output);
        $report = json_decode($output->fetch(), true, 32, \JSON_THROW_ON_ERROR);
        if (0 !== $exit || 0 !== ($report['exit_code'] ?? $report['summary']['exit_code'] ?? null)) {
            throw new RuntimeException('CLI command failed: '.$command);
        }

        return $report['details'] ?? [];
    };
    $run('traceway:setup', ['--signals' => 'all']);
    $run('traceway:doctor', ['--skip-network' => true, '--only' => 'service_name,otlp_endpoint_reachable']);
    $run('traceway:debug:config');
    $run('traceway:debug:instrumentation');
    $run('traceway:benchmark', ['--iterations' => '25']);
    $local = $run('traceway:debug:trace', ['--error' => true]);
    if (empty($local['root.span_id']) || $local['root.span_id'] !== $local['child.parent_span_id']) {
        throw new RuntimeException('The local sample lost its parent span.');
    }
    $dry = $run('traceway:test-export', ['--signal' => 'all', '--skip-network' => true]);
    $sent = $run('traceway:test-export', ['--signal' => 'all']);
    foreach (['traces', 'metrics', 'logs'] as $signal) {
        if ('skipped' !== $dry[$signal.'.status'] || 'accepted' !== $sent[$signal.'.status'] || $argv[2] !== $sent[$signal.'.protocol']) {
            throw new RuntimeException("Unexpected $signal probe result for ".$argv[2]);
        }
    }
    echo $sent['traces.trace_id'];

    exit(0);
}

$request = Request::create('http://localhost'.($argv[1] ?? '/hello/world'));
$response = $kernel->handle($request);
$kernel->terminate($request, $response);

if (200 !== $response->getStatusCode()) {
    fwrite(STDERR, sprintf("Scenario request failed: HTTP %d\n%s\n", $response->getStatusCode(), $response->getContent()));
    exit(1);
}

fwrite(STDOUT, "Scenario OK: ".$response->getContent()."\n");
// Spans flush via the SDK's registered shutdown handler when the process exits.
