<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\API\Trace\SpanKind;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;

/**
 * A CLIENT span and the gen_ai.client.* metrics for every call of a model.
 */
final class TracedPlatform implements PlatformInterface, ResetInterface
{
    use TracerAwareTrait;

    public function __construct(
        private readonly PlatformInterface $platform,
        private readonly string $platformName,
        private readonly string $tracerName = 'opentelemetry-symfony',
        private readonly bool $isTraced = true,
        private readonly ?GenAiMetrics $metrics = null,
        private readonly ?ContentRecorder $content = null,
        private readonly ?ContentPolicy $policy = null,
    ) {
    }

    public function invoke(string|Model $model, array|string|object $input, array $options = []): DeferredResult
    {
        $isTraced = $this->isTraced && $this->isEnabled();
        if (!$isTraced && null === $this->metrics) {
            return $this->platform->invoke($model, $input, $options);
        }

        $attributes = [
            GenAi::OPERATION => GenAi::operationName($model, $this->platform),
            GenAi::PROVIDER => GenAi::providerName($this->platformName),
            GenAi::REQUEST_MODEL => GenAi::modelName($model),
        ];

        $content = $this->policy?->denied() ? null : ($this->content ?? Capture::current()?->ai);
        $open = null;
        if ($isTraced) {
            $span = $this->getTracer()->spanBuilder($attributes[GenAi::OPERATION].' '.$attributes[GenAi::REQUEST_MODEL])
                ->setSpanKind(SpanKind::KIND_CLIENT)
                ->setAttributes($attributes + GenAi::requestAttributes($options))
                ->startSpan();
            if (null !== $content && $span->isRecording() && 'embeddings' !== $attributes[GenAi::OPERATION]) {
                $span->setAttributes($content->input($input));
            }
            $open = OpenSpan::activate($this, $span);
        }

        $inference = new Inference($open?->span, $this->metrics, $content, $attributes);

        try {
            $result = $this->platform->invoke($model, $input, $options);
        } catch (\Throwable $e) {
            $inference->onFailure($e);

            throw $e;
        } finally {
            // The answer is read later, wherever the application does so.
            $open?->release();
        }

        // Something inside read the answer already, and its callbacks will not run again.
        if ('converted' === $result->__debugInfo()['state']) {
            $inference->onResult($result->getResult());

            return $result;
        }

        $result->onConvert(static function (ResultInterface $converted) use ($inference): ResultInterface {
            $inference->onResult($converted);

            return $converted;
        });
        $result->onError($inference->onFailure(...));

        return $result;
    }

    public function getModelCatalog(): ModelCatalogInterface
    {
        return $this->platform->getModelCatalog();
    }

    public function reset(): void
    {
        $this->resetTracer();

        if ($this->platform instanceof ResetInterface) {
            $this->platform->reset();
        }
    }
}
