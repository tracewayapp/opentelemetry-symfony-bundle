<?php

declare(strict_types=1);

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Traceway\OpenTelemetryBundle\Cache\TraceableCachePool;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\QueryDiagnostics;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableMiddleware;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Twig\OpenTelemetryTwigExtension;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$exporter = new InMemoryExporter();
$provider = new TracerProvider(new SimpleSpanProcessor($exporter), new ParentBased(new AlwaysOnSampler()));
Globals::registerInitializer(static fn (Configurator $config) => $config->withTracerProvider($provider));
$sampled = $provider->getTracer('worker');
$dropped = (new TracerProvider([], new AlwaysOffSampler()))->getTracer('worker');

$config = new Configuration();
$config->setMiddlewares([new TraceableMiddleware('worker', onlyWithParent: true, sanitizeStatements: true, diagnostics: new QueryDiagnostics())]);
$db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
$statement = $db->prepare('SELECT 42');
$twig = new OpenTelemetryTwigExtension('worker');
$cache = new TraceableCachePool(new ArrayAdapter(), 'worker', 'items', onlyWithParent: true);
$load = static fn (): int => 42;
$owner = new stdClass();
$live = new WeakMap();
// Keep one statement, cache and template extension for the entire worker lifetime.
// The first (dropped) request populates the cache. Every sampled read must hit it.
gc_disable();

for ($i = 1; $i <= 100000; ++$i) {
    $record = 0 === $i % 2;
    $root = ($record ? $sampled : $dropped)->spanBuilder('request')->startSpan();
    $open = OpenSpan::activate($owner, $root, MainSpan::contextFor($root));
    $live[$root] = true;
    $live[Context::getCurrent()] = true;
    try {
        $result = $statement->executeQuery()->fetchOne();
        $value = $cache->get('item', $load);
        $twig->startTemplate('row')?->end();
    } finally {
        $open->end();
        unset($open, $root);
    }

    $spans = $exporter->getStorage()->exchangeArray([]);
    if (42 !== $result || 42 !== $value || null !== Context::storage()->scope() || ($record ? 4 : 0) !== \count($spans)) {
        throw new RuntimeException("Unexpected output, active scope or span count at request $i.");
    }
    if ($record) {
        $request = $spans[3];
        foreach ([$spans[0], $spans[1], $spans[2]] as $child) {
            if ($child->getParentSpanId() !== $request->getSpanId() || $child->getTraceId() !== $request->getTraceId()) {
                throw new RuntimeException("A child used the wrong request at iteration $i.");
            }
        }
        if (1 !== $request->getAttributes()->get('traceway.db.query.count')
            || 1 !== $request->getAttributes()->get('traceway.cache.hits')
            || 'SELECT ?' !== $spans[0]->getAttributes()->get('db.query.text')) {
            throw new RuntimeException("Stale totals or unsanitized SQL at request $i.");
        }
        unset($request, $child);
    }
    unset($spans);
    if (0 !== \count($live)) {
        throw new RuntimeException("The worker retained the root span or its context after request $i.");
    }
    if (0 === $i % 25000) {
        $bytes = memory_get_usage();
        $baseline ??= $bytes;
        printf("%d alternating requests, zero retained roots or contexts, %d live PHP bytes.\n", $i, $bytes);
        if ($bytes > $baseline + 512 * 1024) {
            throw new RuntimeException('Worker memory grew by more than 512 KiB after warmup.');
        }
    }
}
