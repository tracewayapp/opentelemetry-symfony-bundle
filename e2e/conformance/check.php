<?php

declare(strict_types=1);

// Fails when the checker's report holds a violation that is not explained below, or lacks something the scenario emits.

const OWN_ATTRIBUTES = [
    // Things of Symfony for which no convention exists.
    'cache.hit', 'cache.key', 'cache.pool', 'cache.tags', 'console.command', 'email.to.count', 'kernel.event',
    'messaging.message.class', 'messenger.retry_count', 'twig.template',
    'scheduler.schedule.name', 'scheduler.task.name', 'scheduler.trigger.expression',
    'scheduler.trigger.next_run_at', 'scheduler.trigger.type', 'scheduler.triggered_at',
    'traceway.cache.hits', 'traceway.cache.misses', 'traceway.db.query.count', 'traceway.db.query.duration',
    'traceway.messaging.queue.duration', 'traceway.notifier.recipient_count', 'traceway.rate_limiter.accepted',
    'traceway.rate_limiter.tokens', 'traceway.reason',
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

// These instruments have no registry entries. Check their types and units directly.
const OWN_METRICS = [
    'traceway.instrumentation.events' => ['counter', '{event}'],
    'traceway.messaging.queue.duration' => ['histogram', 's'],
    'traceway.messaging.messages.in_flight' => ['updowncounter', '{message}'],
    'traceway.messaging.messages.failed' => ['counter', '{message}'],
    'traceway.messaging.messages.retried' => ['counter', '{message}'],
    'traceway.messaging.consumers.active' => ['updowncounter', '{consumer}'],
    'traceway.messaging.worker.memory' => ['gauge', 'By'],
];

$json = (string) file_get_contents($argv[1]);
foreach (['private-limiter-key', 'private-notification', 'private-recipient@example.org'] as $secret) {
    if (str_contains($json, $secret)) {
        throw new RuntimeException('A private limiter key or notification field reached the checker.');
    }
}
$report = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);

$problems = $names = $metrics = [];
$exceptionLog = $exceptionEvent = false;
$visit = static function (mixed $node, array $path) use (&$visit, &$problems, &$names, &$metrics, &$exceptionLog, &$exceptionEvent): void {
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
        if (isset($node['instrument'])) {
            $metrics[$node['name']] = true;
            if (isset(OWN_METRICS[$node['name']]) && (OWN_METRICS[$node['name']] !== [$node['instrument'], $node['unit'] ?? null] || empty($node['data_points']))) {
                $problems[$node['name'].': unexpected instrument, unit or empty data points'] = true;
            }
        }
    }
    foreach ($node['live_check_result']['all_advice'] ?? [] as $advice) {
        $attribute = $advice['context']['attribute_key'] ?? null;
        $isExplained = match ($advice['id']) {
            'missing_attribute' => in_array($attribute, OWN_ATTRIBUTES, true),
            'missing_metric' => isset($node['instrument'], OWN_METRICS[$node['name']]),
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

$controllerOnly = 'controller' === getenv('TRACEWAY_KERNEL_MODE');
if ($controllerOnly === isset($names['kernel.request'])) {
    $problems['Unexpected kernel event coverage for the selected mode'] = true;
}

foreach (array_diff([...EXPECTED_SPANS, 'ShopController::checkout', 'messenger.retry_count'], array_keys($names)) as $missing) {
    $problems["$missing: never reached the checker"] = true;
}
foreach (array_diff([...EXPECTED_METRICS, ...array_keys(OWN_METRICS)], array_keys($metrics)) as $missing) {
    $problems["$missing: never reached the checker"] = true;
}

if ([] !== $problems) {
    fwrite(\STDERR, "Not conformant:\n - ".implode("\n - ", array_keys($problems))."\n");
    exit(1);
}

printf("Conformant: %s\n", json_encode($report['statistics']['total_entities_by_type'], \JSON_THROW_ON_ERROR));
