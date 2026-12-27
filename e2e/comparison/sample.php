<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOffSampler;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use Symfony\Component\HttpFoundation\Request;
use Traceway\Comparison\ComparisonKernel;

$mode = $argv[1];
$requests = (int) $argv[2];
$scenario = $argv[3];
$off = 'unsampled' === $scenario;
$expected = match (true) {
    'baseline' === $mode, $off => 0,
    'cache' === $scenario => 22,
    'cache-filtered' === $scenario => 3,
    'controller' === $scenario, 'worldia' === $mode => 2,
    default => 1,
};
$package = match ($mode) {
    'baseline' => null,
    'traceway' => 'traceway/opentelemetry-symfony',
    'worldia' => 'worldia/instrumentation-bundle',
    'official' => 'open-telemetry/opentelemetry-auto-symfony',
};
require __DIR__.'/projects/'.$mode.'/vendor/autoload.php';
require __DIR__.'/kernel.php';

$exporter = new InMemoryExporter();
$provider = new TracerProvider(new SimpleSpanProcessor($exporter), $off ? new AlwaysOffSampler() : new AlwaysOnSampler(), ResourceInfoFactory::emptyResource());
Globals::registerInitializer(static fn (Configurator $config) => $config
    ->withTracerProvider($provider)
    ->withPropagator(TraceContextPropagator::getInstance()));

$kernel = new ComparisonKernel($mode, $scenario);
$kernel->boot();
if ('worldia' === $mode && $provider !== $kernel->getContainer()->get(TracerProviderInterface::class)) {
    throw new RuntimeException('Worldia did not use the shared in-memory provider.');
}
$storage = $exporter->getStorage();
$duration = 0;
$signature = null;
$spanCount = 0;
$warmup = 100;
for ($i = -$warmup; $i < $requests; ++$i) {
    if (0 === $i) {
        gc_collect_cycles();
        $heap = memory_get_usage();
    }
    $start = hrtime(true);
    $request = Request::create('http://localhost/items/42');
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $elapsed = hrtime(true) - $start;

    // Keep validation and exporter cleanup outside the timer. Retain at most one request.
    if (200 !== $response->getStatusCode() || 'item 42' !== $response->getContent()) {
        throw new RuntimeException("Unexpected HTTP response from $mode.");
    }
    if (null !== Context::storage()->scope() || Span::getCurrent()->getContext()->isValid()) {
        throw new RuntimeException("A span remained active after $mode terminated the request.");
    }
    $names = [];
    $server = null;
    $spans = $storage->exchangeArray([]);
    foreach ($spans as $span) {
        $names[] = $span->getName();
        if (SpanKind::KIND_SERVER === $span->getKind()) {
            if (null !== $server) {
                throw new RuntimeException("Multiple SERVER spans for $mode.");
            }
            $server = $span;
        }
    }
    if ($expected !== count($spans) || ($expected > 0 && null === $server)) {
        throw new RuntimeException("Unexpected $scenario spans for $mode: ".implode(', ', $names));
    }
    if ($expected >= 2) {
        $controller = null;
        $controllerName = 'traceway' === $mode ? 'ItemController::__invoke' : 'sf.controller.main';
        foreach ($spans as $span) {
            if ($server->getSpanId() === $span->getParentSpanId()) {
                if (null !== $controller || $controllerName !== $span->getName()) {
                    throw new RuntimeException("Unexpected child of the $mode server span.");
                }
                $controller = $span;
            }
            if ($server->getTraceId() !== $span->getTraceId()) {
                throw new RuntimeException("Unrelated spans for $mode.");
            }
        }
        if (null === $controller) {
            throw new RuntimeException("Expected a single controller directly under the $mode server span.");
        }
        if (str_starts_with($scenario, 'cache')) {
            $cacheName = 'traceway' === $mode ? 'cache.get' : 'get cache.app';
            foreach ($spans as $span) {
                if ($span !== $controller && $span !== $server && ($controller->getSpanId() !== $span->getParentSpanId() || $cacheName !== $span->getName())) {
                    throw new RuntimeException("Unexpected cache span or parent for $mode.");
                }
            }
            $prefix = 'traceway' === $mode ? 'traceway.cache.' : 'cache.';
            $attributes = $server->getAttributes();
            if (19 !== $attributes->get($prefix.'hits') || 1 !== $attributes->get($prefix.'misses')) {
                throw new RuntimeException("Expected 19 cache hits and one miss for $mode.");
            }
        }
    }
    sort($names);
    if (-1 === $i) {
        $signature = $names;
    } elseif ($i >= 0) {
        if ($signature !== $names) {
            throw new RuntimeException("Span names changed between requests for $mode.");
        }
        $duration += $elapsed;
        $spanCount += count($names);
    }
    unset($span, $server, $controller, $attributes, $spans, $request, $response, $names);
}
gc_collect_cycles();
$retained = memory_get_usage() - $heap;
$kernel->shutdown();
$provider->shutdown();
echo json_encode([
    'mode' => $mode,
    'version' => null === $package ? null : InstalledVersions::getPrettyVersion($package),
    'runtime' => [
        'php' => \PHP_VERSION,
        'symfony' => ComparisonKernel::VERSION,
        'framework_bundle' => InstalledVersions::getPrettyVersion('symfony/framework-bundle'),
        'api' => InstalledVersions::getPrettyVersion('open-telemetry/api'),
        'sdk' => InstalledVersions::getPrettyVersion('open-telemetry/sdk'),
        'opentelemetry' => phpversion('opentelemetry') ?: null,
        'ctype' => extension_loaded('ctype'),
        'opcache_cli' => (bool) ini_get('opcache.enable_cli'),
    ],
    'warmup' => $warmup,
    'requests' => $requests,
    'spans' => $spanCount,
    'retained_bytes_delta' => $retained,
    'spans_per_request' => $signature,
    'us_per_request' => $duration / $requests / 1000,
], \JSON_THROW_ON_ERROR)."\n";
