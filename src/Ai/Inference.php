<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\AbstractStreamListener;
use Symfony\AI\Platform\Result\Stream\CompleteEvent;
use Symfony\AI\Platform\Result\Stream\DeltaEvent;
use Symfony\AI\Platform\Result\Stream\ErrorEvent;
use Symfony\AI\Platform\Result\StreamResult;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;

/**
 * One call of a model, from the request until its answer is read, which for a stream is its last chunk.
 *
 * @internal
 */
final class Inference extends AbstractStreamListener
{
    private readonly int|float $start;
    private bool $isFinished = false;
    private bool $hasChunk = false;

    /**
     * @param array<non-empty-string, string> $metricAttributes operation, provider and requested model
     */
    public function __construct(
        private readonly ?SpanInterface $span,
        private readonly ?GenAiMetrics $metrics,
        private readonly ?ContentRecorder $content,
        private readonly array $metricAttributes,
    ) {
        $this->start = hrtime(true);
    }

    /** The answer was never read: the call is over all the same. */
    public function __destruct()
    {
        $this->finish([]);
    }

    public function onResult(ResultInterface $result): void
    {
        if ($result instanceof StreamResult) {
            $result->addListener($this);

            return;
        }

        $this->succeed($result);
    }

    public function onFailure(\Throwable $e): void
    {
        if (null !== $this->span && !$this->isFinished) {
            SpanFailure::record($this->span, $e);
        }

        $this->finish([ErrorAttributes::ERROR_TYPE => ErrorTypeResolver::resolve($e)]);
    }

    public function onDelta(DeltaEvent $event): void
    {
        if (!$this->hasChunk) {
            $this->hasChunk = true;
            $this->span?->setAttribute('gen_ai.response.time_to_first_chunk', $this->elapsed());
            $this->metrics?->recordDuration('gen_ai.client.inference.time_to_first_chunk', $this->elapsed(), $this->metricAttributes);
        }
    }

    public function onComplete(CompleteEvent $event): void
    {
        $this->succeed($event->getResult());
    }

    public function onError(ErrorEvent $event): void
    {
        $this->onFailure($event->getError());
    }

    private function succeed(ResultInterface $result): void
    {
        if ($this->isFinished) {
            return;
        }

        $attributes = GenAi::responseAttributes($result->getMetadata(), $this->metricAttributes[GenAi::PROVIDER] ?? '');

        if (null !== $this->span && null !== $this->content && $this->span->isRecording()) {
            $this->span->setAttributes($this->content->output($result, $attributes['gen_ai.response.finish_reasons'][0] ?? null));
        }

        $this->finish($attributes);
    }

    /**
     * @param array<non-empty-string, bool|int|float|string|list<string>> $attributes
     */
    private function finish(array $attributes): void
    {
        if ($this->isFinished) {
            return;
        }
        $this->isFinished = true;

        $this->span?->setAttributes($attributes);
        $this->span?->end();

        if (null === $this->metrics) {
            return;
        }

        $dimensions = $this->metricAttributes;
        foreach ([GenAi::RESPONSE_MODEL, ErrorAttributes::ERROR_TYPE] as $name) {
            if (\is_string($attributes[$name] ?? null)) {
                $dimensions[$name] = $attributes[$name];
            }
        }

        $isEmbeddings = 'embeddings' === ($dimensions[GenAi::OPERATION] ?? null);
        $this->metrics->recordDuration($isEmbeddings ? 'gen_ai.client.embeddings.duration' : 'gen_ai.client.inference.duration', $this->elapsed(), $dimensions);
        $this->metrics->recordTokens($attributes, $isEmbeddings, $dimensions);
    }

    private function elapsed(): float
    {
        return (hrtime(true) - $this->start) / 1_000_000_000;
    }
}
