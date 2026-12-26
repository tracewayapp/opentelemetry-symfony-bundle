<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Lock;

use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\SharedLockInterface;

/** @internal */
final class TraceableLockFactory extends LockFactory
{
    public function __construct(PersistingStoreInterface $store, private readonly string $tracerName)
    {
        parent::__construct($store);
    }

    public function createLockFromKey(Key $key, ?float $ttl = 300.0, bool $autoRelease = true): SharedLockInterface
    {
        return new TraceableLock(parent::createLockFromKey($key, $ttl, $autoRelease), $this->tracerName);
    }
}
