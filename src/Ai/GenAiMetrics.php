<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\API\Metrics\CounterInterface;
use OpenTelemetry\API\Metrics\HistogramInterface;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\MeterAwareTrait;

/**
 * The gen_ai.* metrics of model calls, agents and tools.
 */
final class GenAiMetrics implements ResetInterface
{
    use MeterAwareTrait;

    private const DURATION_BUCKETS = [0.01, 0.02, 0.04, 0.08, 0.16, 0.32, 0.64, 1.28, 2.56, 5.12, 10.24, 20.48, 40.96, 81.92];
    private const TOKEN_BUCKETS = [1, 4, 16, 64, 256, 1024, 4096, 16384, 65536, 262144, 1048576, 4194304, 16777216, 67108864];

    /** @var array<string, HistogramInterface> */
    private array $histograms = [];

    /** @var array<string, CounterInterface> */
    private array $counters = [];

    public function __construct(
        private readonly string $meterName = 'opentelemetry-symfony',
    ) {
    }

    /**
     * @param non-empty-string                $name
     * @param array<non-empty-string, string> $attributes
     */
    public function recordDuration(string $name, float $seconds, array $attributes): void
    {
        $this->record($name, 's', self::DURATION_BUCKETS, $seconds, $attributes);
    }

    /**
     * Counters for what was spent, histograms for how it spreads over calls; embeddings only have the latter.
     *
     * @param array<array-key, mixed>         $response   attributes of the response, usage among them
     * @param array<non-empty-string, string> $attributes
     */
    public function recordTokens(array $response, bool $isEmbeddings, array $attributes): void
    {
        foreach (['input_tokens', 'output_tokens', 'cache_read.input_tokens', 'cache_write.input_tokens', 'reasoning.output_tokens'] as $kind) {
            $tokens = $response['gen_ai.usage.'.$kind] ?? null;
            if (!\is_int($tokens)) {
                continue;
            }

            if ('input_tokens' === $kind || ('output_tokens' === $kind && !$isEmbeddings)) {
                $this->record(\sprintf('gen_ai.client.%s.operation.%s', $isEmbeddings ? 'embeddings' : 'inference', $kind), '{token}', self::TOKEN_BUCKETS, $tokens, $attributes);
            }

            if (!$isEmbeddings) {
                // The providers' breakdown by text, image and audio does not reach symfony/ai.
                $this->count('gen_ai.client.inference.usage.'.$kind, $tokens, 'reasoning.output_tokens' === $kind ? $attributes : $attributes + ['gen_ai.token.modality' => 'unknown']);
            }
        }
    }

    public function reset(): void
    {
        $this->resetMeter();
        $this->histograms = $this->counters = [];
    }

    /**
     * @param non-empty-string                $name
     * @param list<int|float>                 $buckets
     * @param array<non-empty-string, string> $attributes
     */
    private function record(string $name, string $unit, array $buckets, int|float $value, array $attributes): void
    {
        try {
            $this->histograms[$name] ??= $this->getMeter()->createHistogram($name, $unit, null, ['ExplicitBucketBoundaries' => $buckets]);
            $this->histograms[$name]->record($value, $attributes);
        } catch (\Throwable) {
        }
    }

    /**
     * @param non-empty-string                $name
     * @param array<non-empty-string, string> $attributes
     */
    private function count(string $name, int $value, array $attributes): void
    {
        try {
            $this->counters[$name] ??= $this->getMeter()->createCounter($name, '{token}');
            $this->counters[$name]->add($value, $attributes);
        } catch (\Throwable) {
        }
    }
}
