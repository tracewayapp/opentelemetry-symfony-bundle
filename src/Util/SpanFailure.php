<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Util;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Exception\StackTraceFormatter;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use OpenTelemetry\SemConv\Attributes\ExceptionAttributes;

/**
 * The one place exceptions get onto spans, since their messages quote URLs, credentials and raw input.
 *
 * @internal
 */
final class SpanFailure
{
    /**
     * @param array<string, string> $replace secrets the message may quote => what to put there
     */
    public static function record(SpanInterface $span, \Throwable $e, array $replace = []): void
    {
        self::recordException($span, $e, $replace);
        self::mark($span, $e, $replace);
    }

    /**
     * @param array<string, string> $replace
     */
    public static function recordException(SpanInterface $span, \Throwable $e, array $replace = []): void
    {
        if (!$span->isRecording()) {
            return;
        }

        $span->recordException($e, [
            ExceptionAttributes::EXCEPTION_MESSAGE => self::text($e->getMessage(), $replace),
            ExceptionAttributes::EXCEPTION_STACKTRACE => self::text(StackTraceFormatter::format($e), $replace),
        ]);
    }

    /**
     * @param array<string, string> $replace
     */
    public static function mark(SpanInterface $span, \Throwable $e, array $replace = []): void
    {
        if (!$span->isRecording()) {
            return;
        }

        $span->setAttribute(ErrorAttributes::ERROR_TYPE, ErrorTypeResolver::resolve($e));
        $span->setStatus(StatusCode::STATUS_ERROR, self::text($e->getMessage(), $replace));
    }

    /**
     * @param array<string, string> $replace
     */
    public static function text(string $text, array $replace = []): string
    {
        unset($replace['']);

        return UrlSanitizer::sanitizeText([] === $replace ? $text : strtr($text, $replace));
    }
}
