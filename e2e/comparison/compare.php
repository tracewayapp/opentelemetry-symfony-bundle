<?php

declare(strict_types=1);

$requests = filter_var($argv[1] ?? '', \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20000]]);
$rounds = filter_var($argv[2] ?? '', \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]);
$format = $argv[3] ?? 'text';
$scenario = $argv[4] ?? 'request';
if (!in_array($scenario, ['request', 'unsampled', 'controller', 'cache', 'cache-filtered'], true)) {
    fwrite(\STDERR, "Use SCENARIO=request, unsampled, controller, cache or cache-filtered.\n");
    exit(2);
}

if (false === $requests || false === $rounds || !in_array($format, ['text', 'json'], true)) {
    fwrite(\STDERR, "Use REQUESTS=1..20000, ROUNDS=1..12 and FORMAT=text or json.\n");
    exit(2);
}

$modes = ['baseline', 'traceway', 'worldia'];
if (extension_loaded('opentelemetry') && in_array($scenario, ['request', 'unsampled'], true)) {
    $modes[] = 'official';
}
$samples = [];
$runtime = null;
for ($i = 0; $i < $rounds; ++$i) {
    foreach ($modes as $mode) {
        $process = proc_open(
            [\PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'opcache.enable_cli=1', __DIR__.'/sample.php', $mode, (string) $requests, $scenario],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => \STDERR],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException("Could not start $mode.");
        }
        $line = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        if (0 !== proc_close($process)) {
            throw new RuntimeException("The $mode sample failed.");
        }
        $sample = json_decode($line, true, 16, \JSON_THROW_ON_ERROR);
        $runtime ??= $sample['runtime'];
        if ($runtime !== $sample['runtime']) {
            throw new RuntimeException("The $mode runtime differs from the baseline.");
        }
        $samples[$mode][] = $sample;
    }
    // Rotate the first run to distribute CPU warm-up and scheduler effects.
    $modes[] = array_shift($modes);
}

$rows = [];
foreach ($samples as $mode => $runs) {
    $us = array_column($runs, 'us_per_request');
    sort($us);
    $median = ($us[intdiv($rounds - 1, 2)] + $us[intdiv($rounds, 2)]) / 2;
    foreach ($runs as $run) {
        if ($runs[0]['spans_per_request'] !== $run['spans_per_request']) {
            throw new RuntimeException("Span coverage changed between rounds for $mode.");
        }
    }
    $rows[$mode] = [
        'version' => $runs[0]['version'],
        'median_us_per_request' => round($median, 2),
        'samples_us_per_request' => array_map(static fn (array $run): float => round($run['us_per_request'], 2), $runs),
        'retained_bytes_deltas' => array_column($runs, 'retained_bytes_delta'),
        'measured_spans' => array_sum(array_column($runs, 'spans')),
        'spans_per_request' => $runs[0]['spans_per_request'],
    ];
}

if ('json' === $format) {
    echo json_encode([
        'scenario' => $scenario,
        'runtime' => $runtime,
        'requests_per_round' => $requests,
        'warmup_per_round' => $samples['baseline'][0]['warmup'],
        'rounds' => $rounds,
        'results' => $rows,
    ], \JSON_PRETTY_PRINT | \JSON_THROW_ON_ERROR)."\n";
    exit(0);
}

printf("Scenario %s, PHP %s, Symfony %s, SDK %s, ext-opentelemetry %s\n", $scenario, $runtime['php'], $runtime['symfony'], $runtime['sdk'], $runtime['opentelemetry'] ?? 'absent');
printf("%d rounds of %d requests, 100 warm-up requests per round, local in-memory export\n\n", $rounds, $requests);
printf("%-12s %-12s %13s %10s   %s\n", 'Project', 'Version', 'Median µs/req', 'Spans', 'Span names per request');
foreach ($rows as $mode => $row) {
    printf("%-12s %-12s %12.2f %10d   %s\n", $mode, $row['version'] ?? '-', $row['median_us_per_request'], $row['measured_spans'], implode(', ', $row['spans_per_request']) ?: '-');
}
echo "\nThe median compares round averages for this route. Review span coverage before comparing times.\n";
