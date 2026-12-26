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
    $output = new BufferedOutput();
    $exit = $app->run(new ArrayInput(['command' => 'traceway:test-export', '--format' => 'json']), $output);
    $report = json_decode($output->fetch(), true, 16, \JSON_THROW_ON_ERROR);
    if (0 !== $exit || $report['details']['protocol'] !== $argv[2] || empty($report['details']['trace_id'])) {
        throw new RuntimeException('The CLI export probe failed for '.$argv[2]);
    }
    echo $report['details']['trace_id'];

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
