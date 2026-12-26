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
    public function __construct(
        private readonly bool $workerMetrics = false,
        private readonly bool $tracing = true,
    ) {
    }

    public function toHeaders(Envelope $envelope): array
    {
        $stamp = $envelope->last(TraceContextStamp::class);
        $headers = $this->tracing ? $stamp?->getHeaders() ?? [] : [];
        if (null !== $sent = $stamp?->getSentAt()) {
            $headers['traceway-sent-at'] = (string) $sent;
        }

        return $headers;
    }

    public function toStamps(array $headers): array
    {
        $context = [];
        foreach ($this->tracing ? Globals::propagator()->fields() : [] as $field) {
            $value = $headers[$field] ?? null;
            if (\is_string($value) && '' !== $value) {
                $context[$field] = $value;
            }
        }

        $sent = $headers['traceway-sent-at'] ?? null;
        $sent = is_numeric($sent) && $sent > 0 && is_finite((float) $sent) ? (float) $sent : null;

        return [] === $context && (!$this->workerMetrics || null === $sent) ? [] : [new TraceContextStamp($context, $sent)];
    }
}
