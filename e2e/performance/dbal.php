<?php

declare(strict_types=1);

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\QueryDiagnostics;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableMiddleware;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpanTotals;

require __DIR__.'/checkout.php';

$exporter = new InMemoryExporter();
$provider = new TracerProvider(new SimpleSpanProcessor($exporter));
Globals::registerInitializer(static fn (Configurator $config) => $config->withTracerProvider($provider));
$tracer = $provider->getTracer('benchmark');
$config = new Configuration();
$config->setMiddlewares([new TraceableMiddleware('benchmark', onlyWithParent: true, sanitizeStatements: true, diagnostics: new QueryDiagnostics())]);
$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
$connection->executeStatement('CREATE TABLE users(id INTEGER PRIMARY KEY, name TEXT, city TEXT, tenant TEXT, active INT)');
$connection->executeStatement("INSERT INTO users VALUES (1, 'anonymous', 'city', 'test', 1)");
$statement = $connection->prepare('SELECT id, name, city FROM users u WHERE u.tenant = ? AND u.active = 1 AND u.id = ? ORDER BY u.name');
$statement->bindValue(1, 'test');
$statement->bindValue(2, 1);

$times = [];
for ($n = -100; $n < 400; ++$n) {
    $root = $tracer->spanBuilder('request')->startSpan();
    $scope = MainSpan::contextFor($root)->activate();
    $total = 0;
    $start = hrtime(true);
    for ($i = 0; $i < 30; ++$i) {
        $total += $statement->executeQuery()->fetchOne();
    }
    $end = hrtime(true);
    $scope->detach();
    MainSpanTotals::writeTo($root);
    $root->end();

    $spans = $exporter->getSpans();
    if (30 !== $total || 31 !== count($spans)
        || 'SELECT id, name, city FROM users u WHERE u.tenant = ? AND u.active = ? AND u.id = ? ORDER BY u.name' !== $spans[0]->getAttributes()->get('db.query.text')
        || 30 !== $spans[30]->getAttributes()->get('traceway.db.query.count')
        || 30 !== $spans[30]->getAttributes()->get('traceway.db.query.max_repeat_count')) {
        throw new RuntimeException('Unexpected results, spans, SQL masking or query diagnostics.');
    }
    $exporter->getStorage()->exchangeArray([]);
    if ($n >= 0) {
        $times[] = ($end - $start) / 1000;
    }
}
sort($times);
echo json_encode(['median' => $times[199], 'p95' => $times[379]], \JSON_THROW_ON_ERROR);
