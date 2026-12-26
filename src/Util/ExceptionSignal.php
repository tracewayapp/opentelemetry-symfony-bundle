<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Logs\Severity;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\ReadableSpanInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

/** @internal Supports the OpenTelemetry exception signal migration without retaining exceptions in workers. */
final class ExceptionSignal
{
    private const VARIABLE = 'OTEL_SEMCONV_EXCEPTION_SIGNAL_OPT_IN';

    /** @var \WeakMap<\Throwable, string>|null Last trace that emitted the exception, shared with the Monolog bridge. */
    private static ?\WeakMap $emitted = null;

    /** @return 'logs'|'logs/dup'|null */
    public static function mode(): ?string
    {
        $value = $_SERVER[self::VARIABLE] ?? $_ENV[self::VARIABLE] ?? getenv(self::VARIABLE);

        return 'logs' === $value || 'logs/dup' === $value ? $value : null;
    }

    public static function alreadyEmitted(\Throwable $e, string $traceId): bool
    {
        return $traceId === (self::$emitted[$e] ?? null);
    }

    public static function remember(\Throwable $e, string $traceId): void
    {
        self::$emitted ??= new \WeakMap();
        self::$emitted[$e] = $traceId;
    }

    /** @param array<non-empty-string, string> $attributes */
    public static function emit(SpanInterface $span, \Throwable $e, array $attributes): void
    {
        $traceId = $span->getContext()->getTraceId();
        if (self::alreadyEmitted($e, $traceId)) {
            return;
        }

        try {
            // An async operation can complete under a different active span.
            $context = $span->storeInContext(Context::getCurrent());
            $severity = $span instanceof ReadableSpanInterface && \in_array($span->getKind(), [SpanKind::KIND_CLIENT, SpanKind::KIND_PRODUCER], true)
                ? Severity::WARN : Severity::ERROR;
            $logger = Globals::loggerProvider()->getLogger('opentelemetry-symfony', OpenTelemetryBundle::version(), OpenTelemetryBundle::SCHEMA_URL);
            $builder = $logger->logRecordBuilder()
                ->setContext($context)
                ->setEventName('exception')
                ->setSeverityNumber($severity)
                ->setSeverityText($severity->name)
                ->setException($e)
                ->setAttributes($attributes);

            // An exporter can itself log the exception while emit() runs.
            self::remember($e, $traceId);
            $builder->emit();
        } catch (\Throwable) {
            unset(self::$emitted[$e]);
            Health::record('exception.log.failure');
        }
    }
}
