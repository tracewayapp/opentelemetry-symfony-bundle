<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

/** Additional span attributes for an HTTP Request, ConsoleCommandEvent or Messenger Envelope. */
interface SpanAttributeProviderInterface
{
    /** @return array<non-empty-string, scalar> */
    public function attributes(object $subject): array;
}
