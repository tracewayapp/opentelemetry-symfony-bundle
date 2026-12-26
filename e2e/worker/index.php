<?php

declare(strict_types=1);

use OpenTelemetry\Context\Context;
use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\Conformance\ConformanceKernel;

require dirname(__DIR__).'/conformance/vendor/autoload.php';

$kernel = new ConformanceKernel('worker', false);
$worker = bin2hex(random_bytes(6));
$number = 0;
$previousLiveBytes = 0;
$rssKiB = 0;
$collectEvery = getenv('GC_EVERY');
$collectEvery = false === $collectEvery ? 1 : max(0, (int) $collectEvery);
$handler = static function () use ($kernel, $worker, &$number, &$previousLiveBytes, &$rssKiB): void {
    $request = Request::createFromGlobals();
    $response = $kernel->handle($request);
    $response->headers->set('X-Test-Worker', $worker);
    $response->headers->set('X-Test-Number', (string) ++$number);
    $response->headers->set('X-Test-Heap', (string) memory_get_usage(true));
    $response->headers->set('X-Test-Previous-Live', (string) $previousLiveBytes);
    // Both worker threads share the process. Sample its resident size once per 128 responses.
    if (1 === $number % 128 && is_readable('/proc/self/status')
        && preg_match('/^VmRSS:\s+(\d+)/m', (string) file_get_contents('/proc/self/status'), $match)) {
        $rssKiB = (int) $match[1];
    }
    $response->headers->set('X-Test-Rss-KiB', (string) $rssKiB);
    $response->send();
    $kernel->terminate($request, $response);
    if (null !== Context::storage()->scope()) {
        throw new LogicException('OpenTelemetry scope survived termination');
    }
};

do {
    $next = frankenphp_handle_request($handler);
    if ($collectEvery > 0 && 0 === $number % $collectEvery) {
        gc_collect_cycles();
    }
    $previousLiveBytes = memory_get_usage();
} while ($next);
$kernel->shutdown();
