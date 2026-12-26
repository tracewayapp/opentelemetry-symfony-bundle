<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use OpenTelemetry\API\Globals;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\StampHeaderMapperInterface;

/**
 * Carries the trace context through Symfony 8.2's InteropSerializer, as the plain headers other languages read.
 */
final class TraceContextHeaderMapper implements StampHeaderMapperInterface
{
    public function toHeaders(Envelope $envelope): array
    {
        $stamp = $envelope->last(TraceContextStamp::class);
        $headers = $stamp?->getHeaders() ?? [];
        if (null !== $sent = $stamp?->getSentAt()) {
            $headers['traceway-sent-at'] = (string) $sent;
        }

        return $headers;
    }

    public function toStamps(array $headers): array
    {
        $context = [];
        foreach (Globals::propagator()->fields() as $field) {
            $value = $headers[$field] ?? null;
            if (\is_string($value) && '' !== $value) {
                $context[$field] = $value;
            }
        }

        $sent = $headers['traceway-sent-at'] ?? null;

        return [] === $context ? [] : [new TraceContextStamp($context, is_numeric($sent) ? (float) $sent : null)];
    }
}
