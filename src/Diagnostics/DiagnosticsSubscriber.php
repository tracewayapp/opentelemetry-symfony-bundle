<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Diagnostics;

use OpenTelemetry\API\Trace\SpanInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Ai\ContentRecorder;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SwitchDecision;
use Traceway\OpenTelemetryBundle\Profiling\ProfileLabelProviderInterface;
use Traceway\OpenTelemetryBundle\Profiling\ProfileTransportInterface;
use Traceway\OpenTelemetryBundle\Profiling\PyroscopeTransport;

/** @phpstan-import-type Options from RequestProfile */
final class DiagnosticsSubscriber implements EventSubscriberInterface, ResetInterface
{
    /** @var \WeakMap<Request, array{SpanInterface, ?RequestProfile}> */
    private \WeakMap $active;
    private ?ProfileTransportInterface $transport = null;

    /**
     * @param array{enabled:bool, token:string, max_per_minute:int, max_statements:int, capture_kernel_events:bool, capture_cache:bool, capture_ai_content:bool} $diagnostics
     * @param list<string>                                                                                                                                       $excludedAiContent
     * @param Options                                                                                                                                            $profiling
     * @param (\Closure(): ProfileTransportInterface)|null                                                                                                       $profileTransport
     * @param iterable<ProfileLabelProviderInterface>                                                                                                            $labelProviders
     */
    public function __construct(
        private readonly string $directory,
        private readonly array $diagnostics,
        private readonly array $profiling,
        private readonly array $excludedAiContent = [],
        private readonly ?\Closure $profileTransport = null,
        private readonly iterable $labelProviders = [],
        private readonly ?InstrumentationSwitchInterface $switch = null,
    ) {
        $this->active = new \WeakMap();
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['start', 240], KernelEvents::TERMINATE => ['finish', 512]];
    }

    public function start(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        $span = MainSpan::current();
        if (null === $span || !$span->isRecording()) {
            return;
        }
        try {
            $d = $this->diagnostics;
            $token = $d['enabled'] ? $request->headers->get('X-Traceway-Diagnostics') : null;
            $authorized = null !== $token && \strlen($d['token']) >= 32 && hash_equals($d['token'], $token) && $this->admit();
            if ($authorized) {
                $capture = new Capture($d['capture_kernel_events'], $d['capture_cache'], $d['capture_ai_content'] ? new ContentRecorder(2048, $this->excludedAiContent) : null, $d['max_statements']);
                $capture->attach($span);
                $this->active[$request] = [$span, null];
            }

            if (null !== $profile = $this->startProfile($authorized)) {
                $this->active[$request] = [$span, $profile];
            }
        } catch (\Throwable) {
            Health::record('diagnostics.failure');
        }
    }

    public function finish(TerminateEvent $event): void
    {
        $request = $event->getRequest();
        if (!isset($this->active[$request])) {
            if ($this->transport instanceof PyroscopeTransport) {
                $this->transport->reap();
            }

            return;
        }

        [$span, $profile] = $this->active[$request];
        unset($this->active[$request]);
        Capture::detach($span);
        try {
            if (null !== $profile && null !== $this->transport) {
                $profile->send($span, $this->transport, $request, $this->labelProviders);
            }
        } catch (\Throwable) {
            Health::record('profile.failure');
        }
    }

    public function reset(): void
    {
        if ($this->transport instanceof PyroscopeTransport) {
            $this->transport->reap();
        }
        foreach ($this->active as [$span, $profile]) {
            Capture::detach($span);
            $profile?->stop();
        }
        $this->active = new \WeakMap();
    }

    private function startProfile(bool $authorized): ?RequestProfile
    {
        $p = $this->profiling;
        if (!$p['enabled'] || !($p['active'] ?? true)) {
            return null;
        }
        $rate = $p['request_rate'];
        if (!$authorized && ($rate <= 0 || ($rate < 1 && random_int(1, 1_000_000) > 1_000_000 * $rate))) {
            return null;
        }

        if (null !== $this->switch && !SwitchDecision::allows($this->switch, 'profiling', 'request')) {
            return null;
        }

        if (null === $this->transport && null === $this->profileTransport && !RequestProfile::validEndpoint($p['endpoint'])) {
            Health::record('profile.configuration');

            return null;
        }
        if (!\extension_loaded('excimer') || ('cpu' === $p['clock'] && !\defined('EXCIMER_CPU'))) {
            Health::record('profile.unavailable');

            return null;
        }
        $this->transport ??= null !== $this->profileTransport ? ($this->profileTransport)() : new PyroscopeTransport(
            $p['endpoint'], $p['timeout_ms'], $p['async'] ?? false, $p['max_in_flight'] ?? 4, $p['upload_deadline_ms'] ?? 5,
        );
        if ($this->transport instanceof PyroscopeTransport) {
            if (!$this->transport->available()) {
                Health::record('profile.unavailable');

                return null;
            }
            $this->transport->reap();
            if ($this->transport->full()) {
                Health::record('profile.upload.full');

                return null;
            }
        }

        return new RequestProfile($p);
    }

    /** Shared per cache directory. Contention or an unwritable cache denies the request. */
    private function admit(): bool
    {
        $file = @fopen($this->directory.'/traceway-diagnostics.limit', 'c+');
        if (false === $file) {
            return false;
        }
        try {
            if (!flock($file, \LOCK_EX | \LOCK_NB)) {
                return false;
            }
            $minute = intdiv(time(), 60);
            [$last, $count] = explode(' ', (string) fgets($file, 64).' 0');
            $count = $minute === (int) $last ? (int) $count : 0;
            if ($count >= $this->diagnostics['max_per_minute']) {
                return false;
            }
            $line = $minute.' '.($count + 1);

            return rewind($file) && ftruncate($file, 0) && \strlen($line) === fwrite($file, $line) && fflush($file);
        } finally {
            fclose($file);
        }
    }
}
