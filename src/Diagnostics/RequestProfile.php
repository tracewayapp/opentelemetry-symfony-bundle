<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Diagnostics;

use OpenTelemetry\API\Trace\SpanInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;

/**
 * @phpstan-type Options array{enabled:bool, endpoint:string, application:string, request_rate:float, clock:string, frequency:int, max_depth:int, max_samples:int, timeout_ms:int}
 *
 * @internal
 */
final class RequestProfile
{
    private readonly \ExcimerProfiler $profiler;
    private readonly int $start;
    private ?\ExcimerLog $log = null;

    /** @param Options $options */
    public function __construct(private readonly array $options)
    {
        $this->profiler = new \ExcimerProfiler();
        $this->profiler->setEventType('cpu' === $options['clock'] ? \EXCIMER_CPU : \EXCIMER_REAL);
        $this->profiler->setPeriod(1 / $options['frequency']);
        $this->profiler->setMaxDepth($options['max_depth']);
        $weak = \WeakReference::create($this);
        $this->profiler->setFlushCallback(static function (\ExcimerLog $log) use ($weak): void {
            $profile = $weak->get();
            if (null !== $profile) {
                $profile->profiler->stop();
                $profile->log = $log;
            }
        }, $options['max_samples']);
        $this->start = (int) (microtime(true) * 1e9);
        $this->profiler->start();
    }

    /** Validate after Symfony has resolved environment variables. */
    public static function validEndpoint(string $endpoint): bool
    {
        $url = parse_url($endpoint);

        return false !== $url && '' !== ($url['host'] ?? '')
            && \in_array($url['scheme'] ?? null, ['http', 'https'], true)
            && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment'])
            && !preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint);
    }

    public function stop(): void
    {
        $this->profiler->stop();
        $this->profiler->clearFlushCallback();
    }

    public function send(SpanInterface $span): void
    {
        $this->stop();
        $options = $this->options;
        $context = $span->getContext();
        $duration = max(1, (int) (microtime(true) * 1e9) - $this->start);
        $body = Pprof::encode($this->samples(), $options['clock'], $options['frequency'], $this->start, $duration, $context->getSpanId(), $context->getTraceId());
        if ('' === $body) {
            return;
        }
        $url = rtrim($options['endpoint'], '/').'/ingest?'.http_build_query([
            'name' => $options['application'], 'format' => 'pprof', 'spyName' => 'excimer',
            'from' => intdiv($this->start, 1_000_000_000), 'until' => time() + 1,
        ]);
        $handle = curl_init($url);
        if (false === $handle) {
            return;
        }
        curl_setopt_array($handle, [
            \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
            \CURLOPT_TIMEOUT_MS => $options['timeout_ms'],
            \CURLOPT_POSTFIELDS => $body,
            \CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream'],
            \CURLOPT_WRITEFUNCTION => static fn ($handle, string $chunk): int => \strlen($chunk),
        ]);
        if (false !== curl_exec($handle) && 2 === intdiv((int) curl_getinfo($handle, \CURLINFO_HTTP_CODE), 100)) {
            $span->setAttribute('pyroscope.profile.id', $context->getSpanId());
        } else {
            Health::record('profile.upload.failure');
        }
    }

    /**
     * Excimer 1.2.6 retains strings inside formatCollapsed(). Read the native leaf-first frames instead.
     *
     * @return iterable<array{array<mixed>, int}>
     */
    private function samples(): iterable
    {
        foreach ($this->log ?? $this->profiler->getLog() as $entry) {
            if (null !== $entry) {
                yield [$entry->getTrace(), $entry->getEventCount()];
            }
        }
    }
}
