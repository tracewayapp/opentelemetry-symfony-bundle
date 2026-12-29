<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Diagnostics;

use OpenTelemetry\API\Trace\SpanInterface;
use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Profiling\Profile;
use Traceway\OpenTelemetryBundle\Profiling\ProfileDelivery;
use Traceway\OpenTelemetryBundle\Profiling\ProfileLabelProviderInterface;
use Traceway\OpenTelemetryBundle\Profiling\ProfileLabels;
use Traceway\OpenTelemetryBundle\Profiling\ProfileTransportInterface;

/**
 * @phpstan-type Options array{enabled:bool, endpoint:string, application:scalar, request_rate:float, clock:string, frequency:int, max_depth:int, max_samples:int, timeout_ms:int, active?:bool, async?:bool, max_in_flight?:int, upload_deadline_ms?:int, transport?:?string}
 *
 * @internal
 */
final class RequestProfile
{
    private readonly \ExcimerProfiler $profiler;
    private readonly int $start;
    private readonly int $monotonicStart;
    private ?int $duration = null;
    private ?\ExcimerLog $log = null;

    /** @param Options $options */
    public function __construct(private readonly array $options)
    {
        $this->profiler = new \ExcimerProfiler();
        $this->profiler->setEventType('cpu' === $options['clock'] ? \EXCIMER_CPU : \EXCIMER_REAL);
        $this->profiler->setPeriod(1 / $options['frequency']);
        $this->profiler->setMaxDepth($options['max_depth']);
        $this->start = (int) (microtime(true) * 1e9);
        $this->monotonicStart = hrtime(true);
        $weak = \WeakReference::create($this);
        $this->profiler->setFlushCallback(static function (\ExcimerLog $log) use ($weak): void {
            $profile = $weak->get();
            if (null !== $profile) {
                $profile->profiler->stop();
                $profile->duration = max(1, hrtime(true) - $profile->monotonicStart);
                $profile->log = $log;
            }
        }, $options['max_samples']);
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

    public function stop(): int
    {
        $this->duration ??= max(1, hrtime(true) - $this->monotonicStart);
        $this->profiler->stop();
        $this->profiler->clearFlushCallback();

        return $this->duration;
    }

    /** @param iterable<ProfileLabelProviderInterface> $providers */
    public function send(SpanInterface $span, ProfileTransportInterface $transport, Request $request, iterable $providers): void
    {
        $duration = $this->stop();
        if (!$span->isRecording()) {
            return;
        }
        $options = $this->options;
        $context = $span->getContext();
        $body = Pprof::encode($this->samples(), $options['clock'], $options['frequency'], $this->start, $duration, $context->getSpanId(), $context->getTraceId());
        if ('' === $body) {
            return;
        }
        // Preserve the scalar names that 4.4 passed directly to http_build_query(), including false as "0".
        $application = false === $options['application'] ? '0' : (string) $options['application'];
        $profile = new Profile($body, $application, ProfileLabels::collect($request, $providers), $this->start, $duration);
        match ($transport->send($profile)) {
            ProfileDelivery::Accepted, ProfileDelivery::Pending => $span->setAttribute('pyroscope.profile.id', $context->getSpanId()),
            ProfileDelivery::Full => Health::record('profile.upload.full'),
            ProfileDelivery::TimedOut => Health::record('profile.upload.timeout'),
            ProfileDelivery::Failed => Health::record('profile.upload.failure'),
        };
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
