<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Diagnostics;

use Traceway\OpenTelemetryBundle\Tests\Diagnostics\RequestProfileTest;

// Loaded only inside a single test's child process. No profile leaves the process.
function curl_init(string $url): \stdClass|false
{
    $request = RequestProfileTest::$requests[] = (object) ['url' => $url];

    return null === RequestProfileTest::$response ? false : $request;
}

/** @param array<int, mixed> $options */
function curl_setopt_array(\stdClass $handle, array $options): bool
{
    $handle->options = $options;

    return true;
}

function curl_exec(\stdClass $handle): bool
{
    if (RequestProfileTest::$response instanceof \Throwable) {
        throw RequestProfileTest::$response;
    }

    return 2 === $handle->options[\CURLOPT_WRITEFUNCTION]($handle, 'ok');
}

function curl_getinfo(\stdClass $handle, int $option): int
{
    return \CURLINFO_HTTP_CODE === $option ? RequestProfileTest::$response : 0;
}
