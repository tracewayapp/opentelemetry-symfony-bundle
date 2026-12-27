<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Profiling;

use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Util\Redaction;

/** @internal */
final class ProfileLabels
{
    /**
     * @param iterable<ProfileLabelProviderInterface> $providers
     *
     * @return array<string, string>
     */
    public static function collect(Request $request, iterable $providers): array
    {
        $labels = [];
        $remaining = 32;
        try {
            foreach ($providers as $provider) {
                try {
                    $values = $provider->labels($request);
                } catch (\Throwable) {
                    Health::record('profile.labels.failure');
                    continue;
                }

                foreach ($values as $key => $value) {
                    if (self::valid($key, $value)) {
                        $labels[$key] ??= $value;
                    }
                    if (8 === \count($labels) || 0 === --$remaining) {
                        return $labels;
                    }
                }
            }
        } catch (\Throwable) {
            // A lazy provider may fail during construction.
            Health::record('profile.labels.failure');
        }

        return $labels;
    }

    private static function valid(mixed $key, mixed $value): bool
    {
        return \is_string($key) && \is_string($value)
            && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/D', $key)
            && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/D', $value)
            && !Redaction::sensitive($key) && !Redaction::sensitive(str_replace('_', '-', $key))
            && !\in_array(strtolower(str_replace('_', '', $key)), ['spanid', 'traceid', 'profileid', 'requestid', 'sessionid', 'userid', 'servicename'], true)
            && !preg_match('/^(?:[0-9a-f]{16}){1,2}$/iD', $value);
    }
}
