<?php

declare(strict_types=1);

use OpenTelemetry\Context\Context;
use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\Conformance\ConformanceKernel;

require dirname(__DIR__).'/conformance/vendor/autoload.php';

$kernel = new ConformanceKernel('worker', false);
$worker = bin2hex(random_bytes(6));
$number = 0;
$handler = static function () use ($kernel, $worker, &$number): void {
    $request = Request::createFromGlobals();
    $response = $kernel->handle($request);
    $response->headers->set('X-Test-Worker', $worker);
    $response->headers->set('X-Test-Number', (string) ++$number);
    $response->headers->set('X-Test-Heap', (string) memory_get_usage(true));
    $response->send();
    $kernel->terminate($request, $response);
    if (null !== Context::storage()->scope()) {
        throw new LogicException('OpenTelemetry scope survived termination');
    }
};

do {
    $next = frankenphp_handle_request($handler);
    gc_collect_cycles();
} while ($next);
$kernel->shutdown();
