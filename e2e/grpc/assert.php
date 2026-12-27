<?php

declare(strict_types=1);

namespace Traceway\GrpcTest;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
}

function attribute(array $item, string $key): ?string
{
    foreach ($item['attributes'] ?? [] as $attribute) {
        if ($key === $attribute['key']) {
            return $attribute['value']['stringValue'] ?? $attribute['value']['intValue'] ?? null;
        }
    }

    return null;
}

// The file exporter interleaves signals. Match by identity, independently of batch order.
$spans = $logs = $durations = [];
$file = new \SplFileObject('/output/telemetry.jsonl');
foreach ($file as $line) {
    if (false === $line || '' === trim($line)) {
        continue;
    }
    $batch = json_decode($line, true, 64, \JSON_THROW_ON_ERROR);
    foreach (['Spans' => 'spans', 'Logs' => 'logRecords', 'Metrics' => 'metrics'] as $signal => $items) {
        foreach ($batch['resource'.$signal] ?? [] as $resource) {
            check('traceway-grpc-test' === attribute($resource['resource'], 'service.name'), 'Unexpected service name on '.$signal);
            foreach ($resource['scope'.$signal] as $scope) {
                foreach ($scope[$items] as $item) {
                    if ('Spans' === $signal) {
                        $spans[$item['traceId']][] = $item;
                    } elseif ('Logs' === $signal && 'Reservation attempted' === ($item['body']['stringValue'] ?? null)) {
                        $logs[$item['traceId']][] = $item;
                    } elseif ('Metrics' === $signal && 'http.server.request.duration' === $item['name']) {
                        check('s' === $item['unit'] && 1 === $item['histogram']['aggregationTemporality'], 'Expected a delta histogram in seconds.');
                        foreach ($item['histogram']['dataPoints'] as $point) {
                            $durations[attribute($point, 'http.response.status_code')][] = $point;
                        }
                    }
                }
            }
        }
    }
}

check(2 === \count($spans) && 2 === \count($logs) && 2 === \count($durations), 'Expected two traces, correlated logs and HTTP status series.');
foreach ([200 => ['1', 'available'], 503 => ['2', 'unavailable']] as $status => [$digit, $state]) {
    $trace = str_repeat($digit, 32);
    check(2 === \count($spans[$trace] ?? []), "Expected two spans for HTTP $status.");
    $byName = array_column($spans[$trace], null, 'name');
    $server = $byName['GET /checkout/{state}'] ?? [];
    $child = $byName['checkout.reserve'] ?? [];
    check(2 === ($server['kind'] ?? null) && 1 === ($child['kind'] ?? null), "Missing server or internal span for HTTP $status.");
    check(str_repeat($digit, 16) === $server['parentSpanId'], 'The incoming traceparent was lost.');
    check($server['spanId'] === $child['parentSpanId'] && $server['spanId'] !== $child['spanId'], 'Incorrect child span parent.');
    check((string) $status === attribute($server, 'http.response.status_code'), 'Incorrect HTTP response code.');
    $code = 503 === $status ? 2 : 0;
    check($code === ($server['status']['code'] ?? 0) && $code === ($child['status']['code'] ?? 0), "Incorrect span status for HTTP $status.");
    check((503 === $status ? '503' : null) === attribute($server, 'error.type'), 'Incorrect HTTP error classification.');
    check((503 === $status ? 'RuntimeException' : null) === attribute($child, 'error.type'), 'Incorrect child error classification.');
    if (503 === $status) {
        check(['exception'] === array_column($child['events'] ?? [], 'name'), 'Expected one exception event on the failed reservation.');
    }

    check(1 === \count($logs[$trace] ?? []), "Expected one reservation log for HTTP $status.");
    $log = $logs[$trace][0];
    check($child['spanId'] === $log['spanId'] && $state === attribute($log, 'state'), 'Monolog lost the active child span or context.');

    check(1 === \count($durations[$status] ?? []), "Expected one HTTP $status latency point.");
    $point = $durations[$status][0];
    check('/checkout/{state}' === attribute($point, 'http.route') && 'GET' === attribute($point, 'http.request.method'), 'Incorrect metric route or method.');
    check('1' === $point['count'] && $point['sum'] > 0, 'Expected a single positive duration.');
    check(attribute($server, 'error.type') === attribute($point, 'error.type'), 'Metric and server span disagree on error type.');
    $exemplar = $point['exemplars'][0] ?? [];
    check($trace === ($exemplar['traceId'] ?? null) && $server['spanId'] === ($exemplar['spanId'] ?? null), 'Duration exemplar lost the server span.');
}

echo "OTLP/gRPC verified 4 spans, 2 correlated logs and 2 HTTP duration exemplars.\n";
