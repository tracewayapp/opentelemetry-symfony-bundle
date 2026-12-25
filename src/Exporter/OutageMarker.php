<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Exporter;

/**
 * Remembers that a collector is down, for every PHP process of the application: under PHP-FPM each request is a new one.
 *
 * @internal
 */
final class OutageMarker
{
    /** @var array<string, int> marker file => time until which it is active, for when the file cannot be written */
    private static array $activeUntil = [];

    private readonly string $file;

    public function __construct(
        string $endpoint,
        string $directory,
        private readonly int $cooldown,
        private readonly bool $isDirectoryShared = false,
    ) {
        // Traces, metrics and logs go to different paths of the same collector.
        $parts = parse_url($endpoint);
        $collector = \is_array($parts) ? ($parts['scheme'] ?? '').'://'.($parts['host'] ?? '').':'.($parts['port'] ?? '') : $endpoint;
        $this->file = rtrim($directory, '/').'/otel_outage_'.hash('xxh128', $collector);
    }

    public function isActive(): bool
    {
        if ((self::$activeUntil[$this->file] ?? 0) > time()) {
            return true;
        }

        $since = $this->markedAt();
        if (null === $since) {
            return false;
        }

        // After the cooldown one process finds out whether the collector is back, while the others go on dropping.
        return $since + $this->cooldown > time() || !$this->claimProbe($since);
    }

    public function activate(): void
    {
        self::$activeUntil[$this->file] = time() + $this->cooldown;
        $this->mark();
    }

    public function clear(): void
    {
        unset(self::$activeUntil[$this->file]);
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    private function markedAt(): ?int
    {
        clearstatcache(true, $this->file);
        $stat = @lstat($this->file);

        // In a shared temporary directory, anybody can put a file, a link or a date in the future here.
        if (false === $stat || 0o100000 !== ($stat['mode'] & 0o170000) || $stat['mtime'] > time()) {
            return null;
        }

        return !$this->isDirectoryShared || !\function_exists('posix_geteuid') || posix_geteuid() === $stat['uid'] ? $stat['mtime'] : null;
    }

    private function claimProbe(int $since): bool
    {
        $handle = @fopen($this->file, 'r');
        if (false === $handle) {
            return true;
        }

        try {
            if (!flock($handle, \LOCK_EX | \LOCK_NB) || $since !== $this->markedAt()) {
                return false;
            }
            $this->mark();

            return true;
        } finally {
            fclose($handle);
        }
    }

    private function mark(): void
    {
        // Replaces a link, and the file of another user (a cron job of root's), whose date cannot be changed.
        if (is_link($this->file) || !@touch($this->file)) {
            @unlink($this->file) && @touch($this->file);
        }
    }
}
