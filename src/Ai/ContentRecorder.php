<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Text;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Traceway\OpenTelemetryBundle\Util\ClassName;
use Traceway\OpenTelemetryBundle\Util\Redaction;
use Traceway\OpenTelemetryBundle\Util\UrlSanitizer;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/**
 * What was said to a model and what it answered, in the message format of the GenAI conventions. Opt-in: it is personal data.
 *
 * @internal
 */
final class ContentRecorder
{
    /** @param list<string> $excluded */
    public function __construct(
        private readonly int $maxLength = 4096,
        private readonly array $excluded = [],
    ) {
    }

    public function allows(string $field): bool
    {
        return !\in_array($field, $this->excluded, true);
    }

    /**
     * @param array<mixed>|string|object $input
     *
     * @return array<non-empty-string, string>
     */
    public function input(array|string|object $input): array
    {
        if (\is_string($input)) {
            if (!$this->allows('input_messages')) {
                return [];
            }

            return ['gen_ai.input.messages' => $this->encode([['role' => 'user', 'parts' => [$this->text($input)]]])];
        }

        $messages = match (true) {
            $input instanceof MessageBag => $input->getMessages(),
            $input instanceof MessageInterface => [$input],
            default => [],
        };

        $instructions = [];
        $conversation = [];
        foreach ($messages as $message) {
            if ($message instanceof SystemMessage) {
                if (!$this->allows('system_instructions')) {
                    continue;
                }
                $content = $message->getContent();
                $instructions[] = $this->text(\is_string($content) ? $content : $content->getTemplate());
            } elseif ($this->allows('input_messages') && (!$message instanceof ToolCallMessage || $this->allows('tool_results'))) {
                $conversation[] = $this->message($message);
            }
        }

        return array_filter([
            'gen_ai.system_instructions' => [] === $instructions ? '' : $this->encode($instructions),
            'gen_ai.input.messages' => [] === $conversation ? '' : $this->encode($conversation),
        ]);
    }

    /**
     * @return array<non-empty-string, string>
     */
    public function output(ResultInterface $result, ?string $finishReason): array
    {
        if (!$this->allows('output_messages')) {
            return [];
        }

        $message = ['role' => 'assistant', 'parts' => $this->resultParts($result)];
        if (null !== $finishReason) {
            $message['finish_reason'] = $finishReason;
        }

        return ['gen_ai.output.messages' => $this->encode([$message])];
    }

    /** Arguments and results of tools. */
    public function value(mixed $value): string
    {
        return $this->cut(\is_string($value) ? $value : $this->encode(\is_array($value) ? Redaction::structured($value) : $value));
    }

    /**
     * @return array{role: string, parts: list<array<string, mixed>>}
     */
    private function message(MessageInterface $message): array
    {
        if ($message instanceof ToolCallMessage) {
            return ['role' => 'tool', 'parts' => [['type' => 'tool_call_response', 'id' => $message->getToolCall()->getId(), 'response' => $this->cut($message->asText() ?? '')]]];
        }

        $content = $message instanceof UserMessage || $message instanceof AssistantMessage ? $message->getContent() : [];

        return ['role' => $message->getRole()->value, 'parts' => array_map($this->part(...), array_values($content))];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resultParts(ResultInterface $result): array
    {
        // Only called once the stream has ended, when the answer it gave has been put together.
        if ($result instanceof StreamResult) {
            return array_map($this->part(...), array_values($result->getAssistantMessage()->getContent()));
        }

        if ($result instanceof TextResult) {
            return [$this->text($result->getContent())];
        }

        if ($result instanceof ToolCallResult) {
            return array_map($this->part(...), array_values($result->getContent()));
        }

        $content = $result->getContent();
        if (\is_array($content) && [] !== $content && array_is_list($content) && $content[0] instanceof ResultInterface) {
            return array_merge(...array_map(fn (mixed $part): array => $part instanceof ResultInterface ? $this->resultParts($part) : [], $content));
        }

        return [\is_string($content) ? ['type' => 'blob'] : ['type' => 'text', 'content' => $this->value($content)]];
    }

    /**
     * @return array<string, mixed>
     */
    private function part(object $content): array
    {
        return match (true) {
            $content instanceof Text => $this->text($content->getText()),
            $content instanceof Thinking => ['type' => 'reasoning'] + ($this->allows('reasoning') ? ['content' => $this->cut($content->getContent())] : []),
            $content instanceof ToolCall => ['type' => 'tool_call', 'id' => $content->getId(), 'name' => $content->getName()] + ($this->allows('tool_arguments') ? ['arguments' => $this->value($content->getArguments())] : []),
            // Images, documents and audio are named and never copied into a span.
            default => ['type' => 'blob', 'modality' => strtolower(ClassName::short($content::class))],
        };
    }

    /**
     * @return array{type: 'text', content: string}
     */
    private function text(string $text): array
    {
        return ['type' => 'text', 'content' => $this->cut($text)];
    }

    private function cut(string $text): string
    {
        $text = UrlSanitizer::sanitizeText($text);

        return Utf8::cut($text, $this->maxLength).(\strlen($text) > $this->maxLength ? '…' : '');
    }

    private function encode(mixed $value): string
    {
        return (string) json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR, 16);
    }
}
