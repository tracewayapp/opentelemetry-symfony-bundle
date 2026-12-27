<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Diagnostics;

/**
 * Minimal profile.proto writer for Excimer's leaf-first stack traces.
 * IDs belong on individual samples, never in the profile series labels.
 *
 * @see https://github.com/google/pprof/blob/main/proto/profile.proto
 *
 * @internal
 */
final class Pprof
{
    /** @param iterable<array{array<mixed>, int}> $stacks */
    public static function encode(iterable $stacks, string $clock, int $frequency, int $start, int $duration, string $spanId, string $traceId): string
    {
        $strings = ['', $clock, 'nanoseconds', 'span_id', $spanId, 'trace_id', $traceId];
        $type = self::number(1, 1).self::number(2, 2);
        $period = intdiv(1_000_000_000, $frequency);
        $data = self::bytes(1, $type).self::number(9, $start).self::number(10, $duration)
            .self::bytes(11, $type).self::number(12, $period);
        $labels = self::bytes(3, self::number(1, 3).self::number(2, 4))
            .self::bytes(3, self::number(1, 5).self::number(2, 6));
        $functions = $samples = [];
        $remaining = 524288;
        foreach ($stacks as [$frames, $count]) {
            if ($count < 1 || [] === $frames) {
                continue;
            }
            $sample = '';
            $size = 0;
            foreach ($frames as $frame) {
                $name = self::name($frame);
                $size += \strlen($name) + 1;
                if ($size > 524288) {
                    return '';
                }
                if (!isset($functions[$name])) {
                    $id = \count($strings);
                    $strings[] = mb_scrub($name, 'UTF-8');
                    $functions[$name] = self::number(1, $id);
                    $data .= self::bytes(5, self::number(1, $id).self::number(2, $id))
                        .self::bytes(4, self::number(1, $id).self::bytes(4, self::number(1, $id)));
                }
                $sample .= $functions[$name];
            }
            // Coalesce identical stacks without rebuilding a collapsed text representation.
            if (!isset($samples[$sample])) {
                $remaining -= $size;
                if ($remaining < 0) {
                    return '';
                }
                $samples[$sample] = 0;
            }
            $samples[$sample] += $count;
        }
        foreach ($samples as $sample => $count) {
            $data .= self::bytes(2, $sample.self::number(2, $count * $period).$labels);
        }
        foreach ($strings as $text) {
            $data .= self::bytes(6, $text);
        }

        return [] === $functions ? '' : $data;
    }

    private static function name(mixed $frame): string
    {
        if (!\is_array($frame)) {
            return 'unknown';
        }
        $file = \is_string($frame['file'] ?? null) ? $frame['file'] : 'unknown';
        if (\is_int($frame['closure_line'] ?? null)) {
            return '{closure:'.$file.'('.$frame['closure_line'].')}';
        }
        if (!\is_string($frame['function'] ?? null)) {
            return $file;
        }

        return \is_string($frame['class'] ?? null) ? $frame['class'].'::'.$frame['function'] : $frame['function'];
    }

    private static function bytes(int $field, string $value): string
    {
        return self::varint(($field << 3) | 2).self::varint(\strlen($value)).$value;
    }

    private static function number(int $field, int $value): string
    {
        return self::varint($field << 3).self::varint($value);
    }

    private static function varint(int $value): string
    {
        $encoded = '';
        while ($value >= 128) {
            $encoded .= \chr(($value & 127) | 128);
            $value >>= 7;
        }

        return $encoded.\chr($value & 127);
    }
}
