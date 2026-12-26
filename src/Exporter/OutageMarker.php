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
    private bool $probing = false;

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
        $this->probing = false;
        if ((self::$activeUntil[$this->file] ?? 0) > time()) {
            return true;
        }

        $since = $this->markedAt();
        if (null === $since) {
            $this->probing = isset(self::$activeUntil[$this->file]);
            unset(self::$activeUntil[$this->file]);

            return false;
        }

        // After the cooldown one process finds out whether the collector is back, while the others go on dropping.
        if ($since + $this->cooldown > time() || !$this->claimProbe($since)) {
            return true;
        }
        $this->probing = true;

        return false;
    }

    /** Monitoring must not reserve a probe or extend the outage. */
    public function remainingCooldown(): int
    {
        $since = $this->markedAt();

        return max(0, max(self::$activeUntil[$this->file] ?? 0, null === $since ? 0 : $since + $this->cooldown) - time());
    }

    public function isProbe(): bool
    {
        return $this->probing;
    }

    public function activate(): void
    {
        if ($this->mark()) {
            unset(self::$activeUntil[$this->file]);

            return;
        }

        // Bound fallback state even when a worker uses many endpoints and the directory is read-only.
        if (\count(self::$activeUntil) >= 256 && !isset(self::$activeUntil[$this->file])) {
            array_shift(self::$activeUntil);
        }
        self::$activeUntil[$this->file] = time() + $this->cooldown;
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

    private function mark(): bool
    {
        // Replaces a link, and the file of another user (a cron job of root's), whose date cannot be changed.
        if (is_link($this->file) || !@touch($this->file)) {
            return @unlink($this->file) && @touch($this->file);
        }

        return true;
    }
}
