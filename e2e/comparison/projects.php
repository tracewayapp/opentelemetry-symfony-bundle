<?php

declare(strict_types=1);

// Only the package under test differs. No project loads another project's Composer autoloader.
$variants = [
    'baseline' => [],
    'traceway' => ['traceway/opentelemetry-symfony' => 'dev-local'],
    'worldia' => ['worldia/instrumentation-bundle' => '3.15.0'],
];
if (extension_loaded('opentelemetry')) {
    $variants['official'] = ['open-telemetry/opentelemetry-auto-symfony' => '1.7.*'];
}

foreach ($variants as $mode => $packages) {
    $project = [
        'name' => 'traceway/comparison-'.$mode,
        'require' => $packages + [
            'open-telemetry/sdk' => '1.21.*',
            'open-telemetry/sem-conv' => '^1.38',
            'symfony/framework-bundle' => '8.2.*',
            'symfony/console' => '8.2.*',
            'symfony/yaml' => '8.2.*',
        ],
        'config' => ['allow-plugins' => ['php-http/discovery' => false, 'tbachert/spi' => true]],
    ];
    if ('traceway' === $mode) {
        $project['repositories'] = [[
            'type' => 'path',
            'url' => '/bundle',
            'options' => ['symlink' => true, 'versions' => ['traceway/opentelemetry-symfony' => 'dev-local']],
        ]];
    }

    $directory = __DIR__.'/projects/'.$mode;
    mkdir($directory, 0755, true);
    file_put_contents($directory.'/composer.json', json_encode($project, \JSON_THROW_ON_ERROR | \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
}
