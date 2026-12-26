<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Cancellation;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;

/**
 * An INTERNAL span for each run of an agent, around the model and tool calls it makes.
 */
final class TracedAgent implements AgentInterface, ResetInterface
{
    use TracerAwareTrait;

    public function __construct(
        private readonly AgentInterface $agent,
        private readonly string $tracerName = 'opentelemetry-symfony',
        private readonly bool $isTraced = true,
        private readonly ?GenAiMetrics $metrics = null,
        private readonly ?ContentPolicy $policy = null,
    ) {
    }

    public function call(string|MessageBag|UserMessage $input, array $options = []): ExecutionInterface
    {
        $execution = $this->agent->call($input, $options);
        if (!$this->isTraced || !$this->isEnabled()) {
            return $execution;
        }

        $denied = $this->policy?->denied() ?? false;
        $cancellation = new Cancellation();

        // An agent only runs while its execution is read.
        return new Execution(fn (): \Generator => $this->run($cancellation->forward($execution), $denied), $execution->isStreamed(), $cancellation);
    }

    public function getName(): string
    {
        return $this->agent->getName();
    }

    public function reset(): void
    {
        $this->resetTracer();

        if ($this->agent instanceof ResetInterface) {
            $this->agent->reset();
        }
    }

    private function run(ExecutionInterface $execution, bool $denied): \Generator
    {
        $name = $this->agent->getName();
        $start = hrtime(true);
        $dimensions = [GenAi::OPERATION => 'invoke_agent', GenAi::AGENT => $name];

        $span = $this->getTracer()->spanBuilder('invoke_agent '.$name)
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttributes($dimensions)
            ->startSpan();
        $context = Context::getCurrent()->withContextValue($span);
        if ($denied) {
            $context = ContentPolicy::block($context);
        }
        $open = OpenSpan::activate($this, $span, $context);
        $updates = (static fn (): \Generator => yield from $execution)();

        try {
            while (true) {
                $outer = AgentContext::enter(Context::getCurrent());
                try {
                    $isValid = $updates->valid();
                    $update = $isValid ? $updates->current() : null;
                } finally {
                    AgentContext::leave($outer);
                    // Whoever reads the updates is not part of the agent.
                    $open->detach();
                }

                if (!$isValid) {
                    break;
                }

                if ($update instanceof Result) {
                    $span->setAttributes(GenAi::responseAttributes($update->getResult()->getMetadata(), ''));
                }

                yield $update;

                $open->resume($context);
                $outer = AgentContext::enter(Context::getCurrent());
                try {
                    $updates->next();
                } finally {
                    AgentContext::leave($outer);
                }
            }
        } catch (\Throwable $e) {
            $dimensions[ErrorAttributes::ERROR_TYPE] = ErrorTypeResolver::resolve($e);
            SpanFailure::record($span, $e);

            throw $e;
        } finally {
            $open->end();
            $this->metrics?->recordDuration('gen_ai.invoke_agent.duration', (hrtime(true) - $start) / 1_000_000_000, $dimensions);
        }
    }
}
