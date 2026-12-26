<?php

declare(strict_types=1);

// Runs the application against collectors that fail and with a broken SDK configuration.
// Telemetry may be lost in each case. The application has to answer, and in time.

/**
 * @param array<string, string> $environment
 *
 * @return array{int, string, float} exit code, output and seconds
 */
function runScenario(array $environment): array
{
    $start = hrtime(true);
    $process = proc_open([PHP_BINARY, __DIR__.'/scenario.php', '/ping'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, __DIR__, $environment + getenv());
    $output = (string) stream_get_contents($pipes[1]);

    return [proc_close($process), $output, (hrtime(true) - $start) / 1_000_000_000];
}

function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, strrpos($name, ':') + 1);
}

$failures = [];
$check = static function (string $case, array $result, float $maxSeconds) use (&$failures): float {
    [$exitCode, $output, $seconds] = $result;
    $ok = 0 === $exitCode && str_contains($output, 'Scenario OK') && $seconds < $maxSeconds;
    printf("%s  %s (exit %d, %.2f s, limit %.1f s)\n", $ok ? '  ok' : 'FAIL', $case, $exitCode, $seconds, $maxSeconds);
    if (!$ok) {
        $failures[] = $case;
    }

    return $seconds;
};

$closed = 'http://127.0.0.1:'.freePort();
$check('nothing listens where the collector should be', runScenario(['OTEL_EXPORTER_OTLP_ENDPOINT' => $closed]), 5.0);

// Connections to this socket are accepted by the system and never answered.
$silent = stream_socket_server('tcp://127.0.0.1:0');
$silentEndpoint = 'http://'.stream_socket_get_name($silent, false);
$halfSecond = ['OTEL_EXPORTER_OTLP_ENDPOINT' => $silentEndpoint, 'OTEL_EXPORTER_OTLP_TIMEOUT' => '500'];

// SDK 1.15 waits for four attempts here, SDK 1.21 for one: the limit allows either.
$check('a collector that never answers, with the SDK alone', runScenario($halfSecond), 8.0);

$protected = $halfSecond + ['E2E_KERNEL_ENV' => 'protected'];
$first = $check('a collector that never answers, with outage protection', runScenario($protected), 2.0);
$second = $check('the next process knows about the outage and does not wait', runScenario($protected), 1.0);
if ($second > $first - 0.3) {
    $failures[] = sprintf('the outage was not remembered: %.2f s for the first process, %.2f s for the next', $first, $second);
}
fclose($silent);

$check('a malformed OTEL_RESOURCE_ATTRIBUTES next to sdk.resource_attributes', runScenario(['OTEL_EXPORTER_OTLP_ENDPOINT' => $closed, 'E2E_KERNEL_ENV' => 'protected', 'OTEL_RESOURCE_ATTRIBUTES' => 'garbage,=,x==y']), 5.0);

if ([] !== $failures) {
    fwrite(STDERR, "\nFAILED:\n - ".implode("\n - ", $failures)."\n");
    exit(1);
}

echo "\nThe application came through every failure.\n";
