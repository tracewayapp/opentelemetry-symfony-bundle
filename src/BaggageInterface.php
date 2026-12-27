<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle;

/** Small, non-sensitive values shared with selected downstream services. */
interface BaggageInterface
{
    public function get(string $key): ?string;

    /** @return array<string, string> */
    public function all(): array;

    /**
     * Override values for the duration of the callback. A null value removes the key locally.
     *
     * @template T
     *
     * @param array<string, string|null> $values
     * @param callable(): T              $operation
     *
     * @return T
     */
    public function with(array $values, callable $operation): mixed;
}
