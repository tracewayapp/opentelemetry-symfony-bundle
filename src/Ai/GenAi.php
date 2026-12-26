<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\Metadata\Metadata;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/**
 * Maps symfony/ai to the GenAI semantic conventions 0.1.0, which live in a repository of their own.
 *
 * @internal
 */
final class GenAi
{
    public const OPERATION = 'gen_ai.operation.name';
    public const PROVIDER = 'gen_ai.provider.name';
    public const REQUEST_MODEL = 'gen_ai.request.model';
    public const RESPONSE_MODEL = 'gen_ai.response.model';
    public const AGENT = 'gen_ai.agent.name';
    public const TOOL = 'gen_ai.tool.name';

    /** AiBundle's platform name, up to its first dot => well-known value of gen_ai.provider.name. */
    private const PROVIDERS = [
        'azure' => 'azure.ai.openai',
        'bedrock' => 'aws.bedrock',
        'gemini' => 'gcp.gemini',
        'vertexai' => 'gcp.vertex_ai',
    ];

    /** Report cached tokens apart from the prompt, where the others count them in it. */
    private const PROVIDERS_WITH_SEPARATE_CACHE = ['anthropic', 'aws.bedrock', 'claudecode', 'claude_code'];

    /** Option names of the different providers => attribute and type. */
    private const REQUEST_OPTIONS = [
        'temperature' => ['gen_ai.request.temperature', 'float'],
        'top_p' => ['gen_ai.request.top_p', 'float'],
        'frequency_penalty' => ['gen_ai.request.frequency_penalty', 'float'],
        'presence_penalty' => ['gen_ai.request.presence_penalty', 'float'],
        'top_k' => ['gen_ai.request.top_k', 'int'],
        'seed' => ['gen_ai.request.seed', 'int'],
        'max_tokens' => ['gen_ai.request.max_tokens', 'int'],
        'max_output_tokens' => ['gen_ai.request.max_tokens', 'int'],
        'max_completion_tokens' => ['gen_ai.request.max_tokens', 'int'],
    ];

    public static function providerName(string $platform): string
    {
        $family = explode('.', $platform, 2)[0];

        return self::PROVIDERS[$family] ?? $family;
    }

    /** A model name can carry options, as in "gpt-5?temperature=0.5". */
    public static function modelName(string|Model $model): string
    {
        return Utf8::scrub($model instanceof Model ? $model->getName() : explode('?', $model, 2)[0]);
    }

    public static function operationName(string|Model $model, PlatformInterface $platform): string
    {
        try {
            $model = $model instanceof Model || '' === $model ? $model : $platform->getModelCatalog()->getModel($model);
        } catch (\Throwable) {
            // The call itself reports an unknown model.
        }

        if (!$model instanceof Model) {
            return 'chat';
        }

        return match (true) {
            $model->supports(Capability::INPUT_MESSAGES) => 'chat',
            $model->supports(Capability::EMBEDDINGS) => 'embeddings',
            default => 'generate_content',
        };
    }

    /**
     * @param array<mixed> $options
     *
     * @return array<non-empty-string, bool|int|float|string|list<string>>
     */
    public static function requestAttributes(array $options): array
    {
        $attributes = [];
        foreach (self::REQUEST_OPTIONS as $option => [$attribute, $type]) {
            $value = $options[$option] ?? null;
            if (is_numeric($value)) {
                $attributes[$attribute] = 'int' === $type ? (int) $value : (float) $value;
            }
        }

        $stop = $options['stop_sequences'] ?? $options['stop'] ?? null;
        if (\is_string($stop) || \is_array($stop)) {
            $attributes['gen_ai.request.stop_sequences'] = array_values(array_filter((array) $stop, is_string(...)));
        }
        if (\is_int($options['n'] ?? null) && 1 !== $options['n']) {
            $attributes['gen_ai.request.choice.count'] = $options['n'];
        }
        if (true === ($options['stream'] ?? false)) {
            $attributes['gen_ai.request.stream'] = true;
        }
        if (isset($options['response_format'])) {
            $attributes['gen_ai.output.type'] = 'json';
        }

        return $attributes;
    }

    /**
     * @return array<non-empty-string, int|string|list<string>>
     */
    public static function responseAttributes(Metadata $metadata, string $provider): array
    {
        $attributes = [];

        $finishReason = $metadata->get('finish_reason');
        if ($finishReason instanceof FinishReason) {
            $attributes['gen_ai.response.finish_reasons'] = [$finishReason->getRaw()];
        }

        $usage = $metadata->get('token_usage');
        if ($usage instanceof TokenUsageInterface) {
            $attributes += self::usageAttributes($usage, $provider);
            if (null !== $usage->getModel() && '' !== $usage->getModel()) {
                $attributes[self::RESPONSE_MODEL] = $usage->getModel();
            }
        }

        return $attributes;
    }

    /**
     * @return array<non-empty-string, int>
     */
    private static function usageAttributes(TokenUsageInterface $usage, string $provider): array
    {
        $cacheRead = $usage->getCacheReadTokens();
        $cacheWrite = $usage->getCacheCreationTokens();
        $input = $usage->getPromptTokens();

        // The conventions count cached tokens as input tokens.
        if (null !== $input && \in_array($provider, self::PROVIDERS_WITH_SEPARATE_CACHE, true)) {
            $input += ($cacheRead ?? 0) + ($cacheWrite ?? 0);
        }

        $optional = array_filter([
            'gen_ai.usage.cache_read.input_tokens' => $cacheRead ?? $usage->getCachedTokens(),
            'gen_ai.usage.cache_write.input_tokens' => $cacheWrite,
            'gen_ai.usage.reasoning.output_tokens' => $usage->getThinkingTokens(),
        ]);

        return array_filter([
            'gen_ai.usage.input_tokens' => $input,
            'gen_ai.usage.output_tokens' => $usage->getCompletionTokens(),
        ], is_int(...)) + $optional;
    }
}
