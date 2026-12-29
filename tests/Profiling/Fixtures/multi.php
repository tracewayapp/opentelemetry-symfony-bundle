<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Profiling;

use Traceway\OpenTelemetryBundle\Tests\Profiling\PyroscopeFailuresTest as Scenario;

use function curl_multi_add_handle as nativeAddHandle;

// Loaded only in isolated test processes. No call reaches libcurl's transfer loop.
function curl_version(): array
{
    return ['features' => 'no async DNS' === Scenario::$mode ? 0 : \CURL_VERSION_ASYNCHDNS];
}

function curl_multi_add_handle(\CurlMultiHandle $multi, \CurlHandle $handle): int
{
    if ('refused' === Scenario::$mode) {
        Scenario::$refused = $handle;
    }
    if ('attach failure' === Scenario::$mode) {
        return \CURLM_BAD_EASY_HANDLE;
    }

    return nativeAddHandle($multi, $handle);
}

function curl_multi_exec(\CurlMultiHandle $multi, ?int &$running): int
{
    ++Scenario::$ticks;
    if ('expired' === Scenario::$mode) {
        usleep(20000);
    }

    return 'multi failure' === Scenario::$mode ? \CURLM_BAD_HANDLE : \CURLM_OK;
}

function curl_multi_select(\CurlMultiHandle $multi, float $timeout): int
{
    return 'select failure' === Scenario::$mode ? -1 : 0;
}

function curl_getinfo(\CurlHandle $handle, int $option): int
{
    return 'sent' === Scenario::$mode || ('timer' === Scenario::$mode && Scenario::$ticks >= 3) ? 4 : 0;
}

function curl_multi_info_read(\CurlMultiHandle $multi): array|false
{
    if ('invalid completion' === Scenario::$mode) {
        return ['handle' => null, 'result' => \CURLE_OK];
    }

    $handle = Scenario::$refused;
    Scenario::$refused = null;

    return null === $handle ? false : ['handle' => $handle, 'result' => \CURLE_COULDNT_CONNECT];
}
