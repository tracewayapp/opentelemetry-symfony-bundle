<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Diagnostics;

/**
 * Minimal profile.proto writer for Excimer's collapsed stacks, from root to leaf.
 * IDs belong on individual samples, never in the profile series labels.
 *
 * @see https://github.com/google/pprof/blob/main/proto/profile.proto
 *
 * @internal
 */
final class Pprof
{
    public static function encode(string $stacks, string $clock, int $frequency, int $start, int $duration, string $spanId, string $traceId): string
    {
        if ('' === $stacks || \strlen($stacks) > 524288) {
            return '';
        }
        $strings = ['', $clock, 'nanoseconds', 'span_id', $spanId, 'trace_id', $traceId];
        $type = self::number(1, 1).self::number(2, 2);
        $period = intdiv(1_000_000_000, $frequency);
        $data = self::bytes(1, $type).self::number(9, $start).self::number(10, $duration)
            .self::bytes(11, $type).self::number(12, $period);
        $labels = self::bytes(3, self::number(1, 3).self::number(2, 4))
            .self::bytes(3, self::number(1, 5).self::number(2, 6));
        $functions = [];
        foreach (explode("\n", trim($stacks)) as $stack) {
            $space = strrpos($stack, ' ');
            if (false === $space || ($count = (int) substr($stack, $space + 1)) < 1) {
                continue;
            }
            $sample = '';
            foreach (array_reverse(explode(';', substr($stack, 0, $space))) as $frame) {
                if (!isset($functions[$frame])) {
                    $id = $functions[$frame] = \count($strings);
                    $strings[] = mb_scrub($frame, 'UTF-8');
                    $data .= self::bytes(5, self::number(1, $id).self::number(2, $id))
                        .self::bytes(4, self::number(1, $id).self::bytes(4, self::number(1, $id)));
                }
                $sample .= self::number(1, $functions[$frame]);
            }
            $data .= self::bytes(2, $sample.self::number(2, $count * $period).$labels);
        }
        foreach ($strings as $text) {
            $data .= self::bytes(6, $text);
        }

        return [] === $functions ? '' : $data;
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
