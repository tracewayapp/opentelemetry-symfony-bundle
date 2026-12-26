<?php

declare(strict_types=1);

// Load a trusted checkout against exactly the same dependencies as the candidate.
require dirname(__DIR__, 2).'/vendor/autoload.php';

$source = realpath($argv[1].'/src');
if (false === $source || !is_file($source.'/OpenTelemetryBundle.php')) {
    throw new RuntimeException('Expected the path to a bundle checkout.');
}
spl_autoload_register(static function (string $class) use ($source): void {
    $prefix = 'Traceway\\OpenTelemetryBundle\\';
    if (str_starts_with($class, $prefix)) {
        $file = $source.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (!is_file($file)) {
            throw new RuntimeException('Missing class in benchmark checkout: '.$class);
        }
        require $file;
    }
}, true, true);
