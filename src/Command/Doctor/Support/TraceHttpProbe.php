<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Support;

use OpenTelemetry\SDK\Common\Configuration\Defaults;
use OpenTelemetry\SDK\Common\Configuration\Parser\MapParser;
use Traceway\OpenTelemetryBundle\Command\Support\ExportSignal;

/** @internal Shared by the empty doctor probe and the explicit synthetic export. */
final class TraceHttpProbe
{
    public static function endpoint(EnvReaderInterface $env, ExportSignal $signal = ExportSignal::Traces): string
    {
        $specific = $env->get($signal->option('ENDPOINT'));
        $endpoint = $env->get('OTEL_EXPORTER_OTLP_ENDPOINT') ?? Defaults::OTEL_EXPORTER_OTLP_ENDPOINT;

        return $specific ?? rtrim(substr($endpoint, 0, strcspn($endpoint, '?#')), '/').'/v1/'.$signal->value;
    }

    /** Keep the destination useful for diagnostics without showing credentials or custom paths. */
    public static function displayEndpoint(string $endpoint): string
    {
        $url = parse_url(str_contains($endpoint, '://') ? $endpoint : '//'.$endpoint);
        if (!isset($url['host'])) {
            return '[invalid endpoint]';
        }
        $scheme = isset($url['scheme']) ? $url['scheme'].'://' : '';
        $port = isset($url['port']) ? ':'.$url['port'] : '';
        $path = match ($url['path'] ?? '') {
            '', '/' => '',
            '/v1/traces' => '/v1/traces',
            default => '/…',
        };

        return $scheme.$url['host'].$port.$path;
    }

    /** @return array<string, mixed> */
    public static function options(EnvReaderInterface $env, string $body, string $contentType, float $timeout, ExportSignal $signal = ExportSignal::Traces): array
    {
        $headers = ['Content-Type' => $contentType];
        $configured = $env->get($signal->option('HEADERS')) ?? $env->get('OTEL_EXPORTER_OTLP_HEADERS') ?? '';
        foreach (MapParser::parse($configured) as $key => $value) {
            if (!\is_string($value) || !\is_string($key) || preg_match('/[\x00-\x20\x7F:]/', $key)) {
                throw new \InvalidArgumentException('Invalid OTLP headers.');
            }
            $value = rawurldecode($value);
            if (preg_match('/[\r\n\x00]/', $value)) {
                throw new \InvalidArgumentException('Invalid OTLP headers.');
            }
            if (!\in_array(strtolower($key), ['host', 'content-type', 'content-length', 'transfer-encoding'], true)) {
                $headers[$key] = $value;
            }
        }

        $options = [
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeout,
            'max_duration' => $timeout,
            'max_redirects' => 0,
        ];
        foreach (['CERTIFICATE' => 'cafile', 'CLIENT_CERTIFICATE' => 'local_cert', 'CLIENT_KEY' => 'local_pk'] as $key => $option) {
            $path = $env->get($signal->option($key)) ?? $env->get('OTEL_EXPORTER_OTLP_'.$key);
            if (null !== $path) {
                $options[$option] = $path;
            }
        }

        return $options;
    }
}
