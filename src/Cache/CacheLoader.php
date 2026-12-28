<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Cache;

use Symfony\Contracts\Cache\ItemInterface;

/** @internal One per read, including nested reads inside a cache callback. */
final class CacheLoader
{
    public bool $hit = true;

    /** @param callable $load */
    public function __construct(private readonly mixed $load)
    {
    }

    public function __invoke(ItemInterface $item, bool &$save): mixed
    {
        $this->hit = false;

        return ($this->load)($item, $save);
    }
}
