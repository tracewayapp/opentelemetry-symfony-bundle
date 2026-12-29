<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Profiling;

use OpenTelemetry\SDK\Common\Util\ShutdownHandler;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;

/** @internal */
final class PyroscopeTransport implements ProfileTransportInterface
{
    private readonly bool $available;
    private readonly int $timeoutMs;
    private readonly int $maxInFlight;
    private readonly int $uploadDeadlineMs;
    private ?\CurlMultiHandle $multi = null;
    private bool $registered = false;
    /** @var array<int, \CurlHandle> */
    private array $pending = [];

    public function __construct(
        private readonly string $endpoint,
        int $timeoutMs,
        private readonly bool $async = false,
        int $maxInFlight = 4,
        int $uploadDeadlineMs = 5,
    ) {
        // Runtime env values can bypass configuration bounds.
        $this->timeoutMs = max(1, min(1000, $timeoutMs));
        $this->maxInFlight = max(1, min(16, $maxInFlight));
        $this->uploadDeadlineMs = max(1, min($this->timeoutMs, 100, $uploadDeadlineMs));

        // A synchronous DNS lookup could block curl_multi_exec() past the deadline.
        $curl = \extension_loaded('curl');
        $features = $async && $curl ? (curl_version()['features'] ?? null) : null;
        $this->available = $curl && (!$async || (\is_int($features) && 0 !== ($features & \CURL_VERSION_ASYNCHDNS)));
    }

    /** Also runs at PHP-FPM request shutdown. Never wait for a response here. */
    public function __destruct()
    {
        $this->close();
    }

    private function close(): void
    {
        $this->reap();
        $this->discard('profile.upload.unconfirmed');
    }

    public function available(): bool
    {
        return $this->available;
    }

    public function full(): bool
    {
        return \count($this->pending) >= $this->maxInFlight;
    }

    public function send(Profile $profile): ProfileDelivery
    {
        if (!$this->available) {
            return ProfileDelivery::Failed;
        }
        $this->reap();
        if ($this->full()) {
            return ProfileDelivery::Full;
        }

        $name = $profile->application;
        if ([] !== $profile->labels) {
            $labels = [];
            foreach ($profile->labels as $key => $value) {
                $labels[] = $key.'='.$value;
            }
            $name .= '{'.implode(',', $labels).'}';
        }
        $url = rtrim($this->endpoint, '/').'/ingest?'.http_build_query([
            'name' => $name, 'format' => 'pprof', 'spyName' => 'excimer',
            'from' => intdiv($profile->startNanoseconds, 1_000_000_000),
            'until' => intdiv($profile->startNanoseconds + $profile->durationNanoseconds, 1_000_000_000) + 1,
        ]);
        $handle = curl_init($url);
        if (false === $handle || !curl_setopt_array($handle, [
            \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
            \CURLOPT_TIMEOUT_MS => $this->timeoutMs,
            \CURLOPT_POSTFIELDS => $profile->body,
            \CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream'],
            \CURLOPT_WRITEFUNCTION => static fn ($handle, string $chunk): int => \strlen($chunk),
        ])) {
            return ProfileDelivery::Failed;
        }
        if (!$this->async) {
            return false !== curl_exec($handle) && 2 === intdiv((int) curl_getinfo($handle, \CURLINFO_HTTP_CODE), 100)
                ? ProfileDelivery::Accepted : ProfileDelivery::Failed;
        }

        return $this->upload($handle, \strlen($profile->body));
    }

    /** Make one nonblocking pass, also for requests with no new samples. */
    public function reap(): void
    {
        if ([] === $this->pending || null === $this->multi) {
            return;
        }
        try {
            $this->advance($this->multi);
        } catch (\Throwable) {
            $this->discard('profile.upload.failure');
        }
    }

    private function upload(\CurlHandle $handle, int $bytes): ProfileDelivery
    {
        $deadline = hrtime(true) + $this->uploadDeadlineMs * 1_000_000;
        if (null === $this->multi) {
            $this->multi = curl_multi_init();
            curl_multi_setopt($this->multi, \CURLMOPT_MAXCONNECTS, $this->maxInFlight);
        }
        $multi = $this->multi;
        if (\CURLM_OK !== curl_multi_add_handle($multi, $handle)) {
            return ProfileDelivery::Failed;
        }
        $id = spl_object_id($handle);
        $this->pending[$id] = $handle;
        $sent = $idle = false;
        try {
            do {
                $result = $this->advance($multi, $handle);
                if (null !== $result) {
                    return $result;
                }
                if (curl_getinfo($handle, \CURLINFO_SIZE_UPLOAD_T) >= $bytes) {
                    // The SDK holds a weak reference and runs this before earlier provider shutdowns.
                    if (!$this->registered) {
                        ShutdownHandler::register($this->close(...));
                        $this->registered = true;
                    }
                    $sent = true;

                    return ProfileDelivery::Pending;
                }
                $remaining = $deadline - hrtime(true);
                if ($remaining <= 0) {
                    break;
                }
                $ready = curl_multi_select($multi, $remaining / 1e9);
                if ($ready < 0) {
                    return ProfileDelivery::Failed;
                }
                // Zero also means a libcurl timer fired. Drive it again without spinning if no socket is ready.
                if (0 === $ready && $idle && $deadline - hrtime(true) > 100_000) {
                    usleep(100);
                }
                $idle = 0 === $ready;
            } while (hrtime(true) < $deadline);

            return ProfileDelivery::TimedOut;
        } catch (\Throwable) {
            unset($this->pending[$id]);
            $this->discard('profile.upload.failure');

            return ProfileDelivery::Failed;
        } finally {
            if (!$sent && isset($this->pending[$id])) {
                curl_multi_remove_handle($multi, $handle);
                unset($this->pending[$id]);
            }
        }
    }

    /** Read all completions. Only the current request can still update its span. */
    private function advance(\CurlMultiHandle $multi, ?\CurlHandle $current = null): ?ProfileDelivery
    {
        if (\CURLM_OK !== curl_multi_exec($multi, $running)) {
            throw new \RuntimeException('Unable to advance profile uploads.');
        }

        $result = null;
        while (false !== $info = curl_multi_info_read($multi)) {
            $handle = $info['handle'];
            if (!$handle instanceof \CurlHandle) {
                throw new \RuntimeException('Unexpected profile upload handle.');
            }
            $success = \CURLE_OK === $info['result'] && 2 === intdiv((int) curl_getinfo($handle, \CURLINFO_HTTP_CODE), 100);
            curl_multi_remove_handle($multi, $handle);
            unset($this->pending[spl_object_id($handle)]);
            if ($handle === $current) {
                $result = $success ? ProfileDelivery::Accepted : ProfileDelivery::Failed;
            } elseif (!$success) {
                Health::record('profile.upload.failure');
            }
        }

        return $result;
    }

    /** @param non-empty-string $reason */
    private function discard(string $reason): void
    {
        foreach ($this->pending as $handle) {
            Health::record($reason);
        }
        $this->pending = [];
        $this->multi = null;
    }
}
