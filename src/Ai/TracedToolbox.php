<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Agent\Toolbox\ToolResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;

/**
 * An INTERNAL span for every tool an agent calls.
 */
final class TracedToolbox implements ToolboxInterface, ResetInterface
{
    use TracerAwareTrait;

    public function __construct(
        private readonly ToolboxInterface $toolbox,
        private readonly string $agentName,
        private readonly string $tracerName = 'opentelemetry-symfony',
        private readonly bool $isTraced = true,
        private readonly ?GenAiMetrics $metrics = null,
        private readonly ?ContentRecorder $content = null,
        private readonly ?ContentPolicy $policy = null,
    ) {
    }

    public function getTools(): array
    {
        return $this->toolbox->getTools();
    }

    public function execute(ToolCall $toolCall): ToolResult
    {
        // First of all, since a Fiber without a context makes OpenTelemetry raise a warning.
        $inherited = null !== \Fiber::getCurrent() ? AgentContext::current()?->activate() : null;

        try {
            return $this->isTraced && $this->isEnabled() ? $this->traced($toolCall) : $this->toolbox->execute($toolCall);
        } finally {
            $inherited?->detach();
        }
    }

    public function reset(): void
    {
        $this->resetTracer();

        if ($this->toolbox instanceof ResetInterface) {
            $this->toolbox->reset();
        }
    }

    private function traced(ToolCall $toolCall): ToolResult
    {
        $content = $this->policy?->denied() ? null : ($this->content ?? Capture::current()?->ai);
        $start = hrtime(true);
        $dimensions = [GenAi::OPERATION => 'execute_tool', GenAi::TOOL => $toolCall->getName(), GenAi::AGENT => $this->agentName];

        $span = $this->getTracer()->spanBuilder('execute_tool '.$toolCall->getName())
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttributes($dimensions)
            ->setAttribute('gen_ai.tool.type', 'function')
            ->setAttribute('gen_ai.tool.call.id', $toolCall->getId())
            ->startSpan();
        if ($content?->allows('tool_arguments') && $span->isRecording()) {
            $span->setAttribute('gen_ai.tool.call.arguments', $content->value($toolCall->getArguments()));
        }
        $open = OpenSpan::activate($this, $span);

        try {
            $result = $this->toolbox->execute($toolCall);
            if ($content?->allows('tool_results') && $span->isRecording()) {
                $span->setAttribute('gen_ai.tool.call.result', $content->value($result->getResult()));
            }

            return $result;
        } catch (\Throwable $e) {
            // Wrapped by the toolbox in an exception of its own.
            $cause = $e->getPrevious() ?? $e;
            $dimensions[ErrorAttributes::ERROR_TYPE] = ErrorTypeResolver::resolve($cause);
            SpanFailure::record($span, $cause);

            throw $e;
        } finally {
            $open->end();
            $this->metrics?->recordDuration('gen_ai.execute_tool.duration', (hrtime(true) - $start) / 1_000_000_000, $dimensions);
        }
    }
}
