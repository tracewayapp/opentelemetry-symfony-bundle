<?php

declare(strict_types=1);

use OpenTelemetry\SDK\Trace\TracerProvider;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbSpanBudget;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\SqlSummary;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;

require __DIR__.'/checkout.php';

SqlSummary::of('SELECT * FROM users', 'mysql');
$before = memory_get_usage();
for ($i = 1; $i < 256; ++$i) {
    $sql = "SELECT * FROM users WHERE notes = '".str_repeat('x', 7890).$i."'";
    SqlSummary::of($sql, 'mysql');
}
unset($sql);
$growth = memory_get_usage() - $before;
printf("SQL summary cache grew by %d live PHP bytes for 255 distinct statements.\n", $growth);
if ($growth > 512 * 1024) {
    throw new RuntimeException('The SQL summary cache retained more than 512 KiB.');
}

// Keep the middleware alive for the whole run. Each request must release its
// counter as soon as the span goes out of scope, even between GC cycles.
$provider = new TracerProvider([]);
$tracer = $provider->getTracer('memory');
$budget = new DbSpanBudget(1);
$spans = new WeakMap();
gc_disable();
for ($i = 1; $i <= 100000; ++$i) {
    $root = $tracer->spanBuilder('request')->startSpan();
    $spans[$root] = true;
    $scope = MainSpan::contextFor($root)->activate();
    try {
        if (!$budget->tryAcquire() || $budget->tryAcquire() || 1 !== $budget->dropped()) {
            throw new RuntimeException('A request inherited another request’s DB span count.');
        }
    } finally {
        $scope->detach();
        $root->end();
        unset($scope, $root);
    }
    if (0 === $i % 25000) {
        $live = memory_get_usage();
        $baseline ??= $live;
        printf("%d requests, %d live spans, %d live PHP bytes.\n", $i, count($spans), $live);
        if (0 !== count($spans) || $live > $baseline + 512 * 1024) {
            throw new RuntimeException('The DB span limit retained per-request state.');
        }
    }
}
