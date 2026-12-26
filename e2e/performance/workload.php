<?php

declare(strict_types=1);

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Traceway\OpenTelemetryBundle\Cache\TraceableCachePool;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableMiddleware;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpanTotals;
use Traceway\OpenTelemetryBundle\Twig\OpenTelemetryTwigExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

require __DIR__.'/checkout.php';

$mode = $argv[2];
$sampled = 'sampled' === $mode;
$bare = 'bare' === $mode;
$threshold = isset($argv[3]) ? (int) $argv[3] : null;
$exporter = new InMemoryExporter();
$provider = new TracerProvider(new SimpleSpanProcessor($exporter), new ParentBased($sampled ? new AlwaysOnSampler() : new AlwaysOffSampler()));
Globals::registerInitializer(static fn (Configurator $config) => $config->withTracerProvider($provider));
$tracer = $provider->getTracer('benchmark');

$config = new Configuration();
$cache = new ArrayAdapter();
$twig = new Environment(new ArrayLoader(['row' => '{{ id }}']));
if (!$bare) {
    $config->setMiddlewares([new TraceableMiddleware('benchmark', false, true)]);
    $cache = null === $threshold
        ? new TraceableCachePool($cache, 'benchmark', 'app')
        : new TraceableCachePool($cache, 'benchmark', 'app', onlyWithParent: true, minDurationMs: $threshold, redactKeys: true, missesAreSpans: true);
    $twig->addExtension(new OpenTelemetryTwigExtension('benchmark'));
}
$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
$statement = $connection->prepare('SELECT 1');
$template = $twig->load('row');
$load = static fn (): int => 1;
$times = $cacheTimes = $twigTimes = [];
for ($n = -40; $n < 300; ++$n) {
    $root = $tracer->spanBuilder('request')->startSpan();
    $scope = null === $threshold ? $root->activate() : MainSpan::contextFor($root)->activate();
    $start = hrtime(true);
    $total = 0;
    for ($i = 0; $i < 30; ++$i) {
        $total += $statement->executeQuery()->fetchOne();
    }
    if (null !== $threshold) {
        $cacheStart = hrtime(true);
    }
    for ($i = 0; $i < 20; ++$i) {
        $total += $cache->get('item', $load);
    }
    if (null !== $threshold) {
        $twigStart = hrtime(true);
    }
    for ($i = 0; $i < 50; ++$i) {
        $total += (int) $template->render(['id' => 1]);
    }
    $end = hrtime(true);
    $scope->detach();
    $expected = $sampled ? 101 : 0;
    $minimum = $expected;
    if (null !== $threshold) {
        $totals = MainSpanTotals::forSpan($root);
        $misses = -40 === $n ? 1 : 0;
        if (30 !== $totals->queries || $misses !== $totals->cacheMisses || 20 - $misses !== $totals->cacheHits) {
            throw new RuntimeException('Missing DBAL or cache operations on the main span.');
        }
        // A slow hit may cross the threshold. The first cache miss must always be traced.
        if ($threshold > 0) {
            $minimum = 81 + $misses;
        }
        if ($n >= 0) {
            $cacheTimes[] = ($twigStart - $cacheStart) / 1000;
            $twigTimes[] = ($end - $twigStart) / 1000;
        }
    }
    $root->end();
    $count = count($exporter->getStorage());
    if (100 !== $total || $count < $minimum || $count > $expected) {
        throw new RuntimeException('Unexpected results or exported span count for '.$mode);
    }
    $exporter->getStorage()->exchangeArray([]);
    if ($n >= 0) {
        $times[] = ($end - $start) / 1000;
    }
}
sort($times);
$result = ['median' => $times[149], 'p95' => $times[284]];
if (null !== $threshold) {
    sort($cacheTimes);
    sort($twigTimes);
    $result += ['cache' => $cacheTimes[149], 'twig' => $twigTimes[149]];
}
echo json_encode($result, JSON_THROW_ON_ERROR);
