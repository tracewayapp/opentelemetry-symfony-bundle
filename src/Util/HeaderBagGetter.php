<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

use OpenTelemetry\Context\Propagation\ExtendedPropagationGetterInterface;
use Symfony\Component\HttpFoundation\HeaderBag;

/** @internal Read only the headers requested by the active propagators. */
final class HeaderBagGetter implements ExtendedPropagationGetterInterface
{
    public function get(mixed $carrier, string $key): ?string
    {
        return $carrier instanceof HeaderBag ? $carrier->get($key) : null;
    }

    public function getAll(mixed $carrier, string $key): array
    {
        return $carrier instanceof HeaderBag ? array_values(array_filter($carrier->all($key), \is_string(...))) : [];
    }

    public function keys(mixed $carrier): array
    {
        return $carrier instanceof HeaderBag ? array_values($carrier->keys()) : [];
    }
}
