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

const DEPRECATED_ATTRIBUTES = [
    // Emitted next to messaging.system.name, for backends that do not know the new name yet.
    'messaging.system',
];

const EXPECTED_SPANS = [
    'GET /checkout/{id}', 'GET /fail', 'GET /stream', 'GET', 'POST', 'checkout', 'cache.get', 'cache.delete', 'cache.invalidate_tags',
    'INSERT users', 'SELECT users users', 'BEGIN shop', 'SELECT missing', 'twig.render page', 'twig.render part',
    'create', 'send', 'send Order', 'process Order', 'process Cleanup', 'app:import',
];

const EXPECTED_METRICS = [
    'http.server.request.duration', 'http.server.active_requests', 'http.client.request.duration', 'db.client.operation.duration',
    'messaging.client.consumed.messages', 'messaging.process.duration', 'messaging.client.sent.messages',
];

$report = json_decode((string) file_get_contents($argv[1]), true, 512, \JSON_THROW_ON_ERROR);

$problems = $names = [];
$visit = static function (mixed $node, array $path) use (&$visit, &$problems, &$names): void {
    if (!is_array($node)) {
        return;
    }
    if (is_string($node['name'] ?? null)) {
        $path[] = $node['name'];
        $names[$node['name']] = true;
    }
    foreach ($node['live_check_result']['all_advice'] ?? [] as $advice) {
        $attribute = $advice['context']['attribute_key'] ?? null;
        $isExplained = match ($advice['id']) {
            'missing_attribute' => in_array($attribute, OWN_ATTRIBUTES, true) || 1 === preg_match('/^(?:traceway|scheduler)\./', (string) $attribute),
            'deprecated' => in_array($attribute, DEPRECATED_ATTRIBUTES, true),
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

foreach (array_diff([...EXPECTED_SPANS, ...EXPECTED_METRICS], array_keys($names)) as $missing) {
    $problems["$missing: never reached the checker"] = true;
}

if ([] !== $problems) {
    fwrite(\STDERR, "Not conformant:\n - ".implode("\n - ", array_keys($problems))."\n");
    exit(1);
}

printf("Conformant: %s\n", json_encode($report['statistics']['total_entities_by_type'], \JSON_THROW_ON_ERROR));
