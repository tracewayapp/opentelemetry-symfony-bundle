<?php

declare(strict_types=1);

// Fails when the checker's report holds a violation that is not explained below, or lacks something the scenario emits.

const OWN_ATTRIBUTES = [
    // Things of Symfony for which no convention exists.
    'cache.hit', 'cache.key', 'cache.pool', 'cache.tags', 'console.command', 'email.to.count', 'kernel.event',
    'messaging.message.class', 'twig.template',
    // What the application and Symfony put into the context of their log records.
    'command', 'id', 'message',
];

const EXPECTED_SPANS = [
    'GET /checkout/{id}', 'GET /fail', 'GET /stream', 'GET', 'POST', 'checkout', 'cache.get', 'cache.delete', 'cache.invalidate_tags',
    'INSERT users', 'SELECT users users', 'BEGIN shop', 'SELECT missing', 'twig.render page', 'twig.render part',
    'create', 'send', 'send Order', 'process Order', 'process Cleanup', 'app:import',
    'notifier.send', 'rate_limiter.consume',
];

const EXPECTED_METRICS = [
    'http.server.request.duration', 'http.server.active_requests', 'http.client.request.duration', 'db.client.operation.duration',
    'messaging.client.consumed.messages', 'messaging.process.duration', 'messaging.client.sent.messages',
];

$json = (string) file_get_contents($argv[1]);
foreach (['private-limiter-key', 'private-notification', 'private-recipient@example.org'] as $secret) {
    if (str_contains($json, $secret)) {
        throw new RuntimeException('A private limiter key or notification field reached the checker.');
    }
}
$report = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

$problems = $names = [];
$exceptionLog = $exceptionEvent = false;
$visit = static function (mixed $node, array $path) use (&$visit, &$problems, &$names, &$exceptionLog, &$exceptionEvent): void {
    if (!is_array($node)) {
        return;
    }
    if ('exception' === ($node['event_name'] ?? null)) {
        $exceptionLog = true;
        if (empty($node['trace_id']) || empty($node['span_id'])) {
            $problems['Exception log missing trace or span ID'] = true;
        }
    }
    if ('exception' === ($node['name'] ?? null) && isset($node['timestamp'])) {
        $exceptionEvent = true;
    }
    if (is_string($node['name'] ?? null)) {
        $path[] = $node['name'];
        $names[$node['name']] = true;
    }
    foreach ($node['live_check_result']['all_advice'] ?? [] as $advice) {
        $attribute = $advice['context']['attribute_key'] ?? null;
        $isExplained = match ($advice['id']) {
            'missing_attribute' => in_array($attribute, OWN_ATTRIBUTES, true) || 1 === preg_match('/^(?:traceway|scheduler)\./', (string) $attribute),
            default => false,
        };
        if ('violation' === $advice['level'] && !$isExplained) {
            $problems[implode(' > ', array_slice($path, -2)).': '.$advice['message']] = true;
        }
    }
    foreach ($node as $child) {
        $visit($child, $path);
    }
};
$visit($report['samples'] ?? [], []);

$mode = getenv('OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN');
if ($exceptionLog !== in_array($mode, ['logs', 'logs/dup'], true) || $exceptionEvent !== ('logs' !== $mode)) {
    $problems['Unexpected exception signal for '.($mode ?: 'span events')] = true;
}

foreach (array_diff([...EXPECTED_SPANS, ...EXPECTED_METRICS], array_keys($names)) as $missing) {
    $problems["$missing: never reached the checker"] = true;
}

if ([] !== $problems) {
    fwrite(\STDERR, "Not conformant:\n - ".implode("\n - ", array_keys($problems))."\n");
    exit(1);
}

printf("Conformant: %s\n", json_encode($report['statistics']['total_entities_by_type'], \JSON_THROW_ON_ERROR));
