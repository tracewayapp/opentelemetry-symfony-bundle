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
use Traceway\OpenTelemetryBundle\Twig\OpenTelemetryTwigExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

require __DIR__.'/checkout.php';

$mode = $argv[2];
$sampled = 'sampled' === $mode;
$bare = 'bare' === $mode;
$exporter = new InMemoryExporter();
$provider = new TracerProvider(new SimpleSpanProcessor($exporter), new ParentBased($sampled ? new AlwaysOnSampler() : new AlwaysOffSampler()));
Globals::registerInitializer(static fn (Configurator $config) => $config->withTracerProvider($provider));
$tracer = $provider->getTracer('benchmark');

$config = new Configuration();
$cache = new ArrayAdapter();
$twig = new Environment(new ArrayLoader(['row' => '{{ id }}']));
if (!$bare) {
    $config->setMiddlewares([new TraceableMiddleware('benchmark', false, true)]);
    $cache = new TraceableCachePool($cache, 'benchmark', 'app');
    $twig->addExtension(new OpenTelemetryTwigExtension('benchmark'));
}
$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
$statement = $connection->prepare('SELECT 1');
$template = $twig->load('row');
$load = static fn (): int => 1;
$times = [];
for ($n = -40; $n < 300; ++$n) {
    $root = $tracer->spanBuilder('request')->startSpan();
    $scope = $root->activate();
    $start = hrtime(true);
    $total = 0;
    for ($i = 0; $i < 30; ++$i) {
        $total += $statement->executeQuery()->fetchOne();
    }
    for ($i = 0; $i < 20; ++$i) {
        $total += $cache->get('item', $load);
    }
    for ($i = 0; $i < 50; ++$i) {
        $total += (int) $template->render(['id' => 1]);
    }
    $elapsed = hrtime(true) - $start;
    $scope->detach();
    $root->end();
    if (100 !== $total || count($exporter->getStorage()) !== ($sampled ? 101 : 0)) {
        throw new RuntimeException('Unexpected results or exported span count for '.$mode);
    }
    $exporter->getStorage()->exchangeArray([]);
    if ($n >= 0) {
        $times[] = $elapsed / 1000;
    }
}
sort($times);
echo json_encode(['median' => $times[149], 'p95' => $times[284]], JSON_THROW_ON_ERROR);
