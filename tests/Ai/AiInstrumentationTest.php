<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Ai;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Agent;
use Symfony\AI\Agent\Toolbox\FiberToolExecutor;
use Symfony\AI\Agent\Toolbox\Toolbox;
use Symfony\AI\Agent\Toolbox\ToolFactory\MemoryToolFactory;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Traceway\OpenTelemetryBundle\Ai\ContentPolicy;
use Traceway\OpenTelemetryBundle\Ai\ContentRecorder;
use Traceway\OpenTelemetryBundle\Ai\GenAi;
use Traceway\OpenTelemetryBundle\Ai\GenAiMetrics;
use Traceway\OpenTelemetryBundle\Ai\TracedAgent;
use Traceway\OpenTelemetryBundle\Ai\TracedPlatform;
use Traceway\OpenTelemetryBundle\Ai\TracedToolbox;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\AiInstrumentationPass;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\WeatherTool;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

/** Runs symfony/ai's own agent, toolbox and platform, with scripted answers instead of a model. */
#[RequiresMethod(DeferredResult::class, 'onConvert')]
final class AiInstrumentationTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testModelCall(): void
    {
        $answer = self::answer(new TextResult('Hello'), new TokenUsage(promptTokens: 10, completionTokens: 5, thinkingTokens: 2, model: 'gpt-5-2026-08'));
        $result = $this->platform(static fn () => $answer)->invoke('gpt-5', self::messages(), ['temperature' => 0.5, 'max_output_tokens' => 100, 'stop' => 'END']);
        self::assertSame([], $this->exporter->getSpans(), 'the call lasts until its answer is read');

        self::assertSame('Hello', $result->asText());

        $span = $this->span('chat gpt-5');
        self::assertSame(SpanKind::KIND_CLIENT, $span->getKind());
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        self::assertEquals([
            'gen_ai.operation.name' => 'chat',
            'gen_ai.provider.name' => 'openai',
            'gen_ai.request.model' => 'gpt-5',
            'gen_ai.request.temperature' => 0.5,
            'gen_ai.request.max_tokens' => 100,
            'gen_ai.request.stop_sequences' => ['END'],
            'gen_ai.response.model' => 'gpt-5-2026-08',
            'gen_ai.response.finish_reasons' => ['stop'],
            'gen_ai.usage.input_tokens' => 10,
            'gen_ai.usage.output_tokens' => 5,
            'gen_ai.usage.reasoning.output_tokens' => 2,
        ], $span->getAttributes()->toArray(), 'and nothing of what was said');
        self::assertNull(Context::storage()->scope());
    }

    #[DataProvider('cacheReports')]
    public function testCachedTokensAreCountedAsInputOnce(string $platform, int $expectedInput): void
    {
        $answer = self::answer(new TextResult('ok'), new TokenUsage(promptTokens: 100, completionTokens: 1, cacheCreationTokens: 20, cacheReadTokens: 30));

        $this->platform(static fn () => $answer, $platform)->invoke('m', 'hi')->asText();

        $attributes = $this->span('chat m')->getAttributes();
        self::assertSame($expectedInput, $attributes->get('gen_ai.usage.input_tokens'));
        self::assertSame(30, $attributes->get('gen_ai.usage.cache_read.input_tokens'));
        self::assertSame(20, $attributes->get('gen_ai.usage.cache_write.input_tokens'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function cacheReports(): iterable
    {
        yield 'reported apart from the prompt' => ['anthropic', 150];
        yield 'included in the prompt' => ['openai', 100];
    }

    public function testStreamedAnswerIsOverWithItsLastChunk(): void
    {
        $result = $this->platform(static fn () => new StreamResult((static function (): \Generator {
            yield new TextDelta('Hel');
            yield new TextDelta('lo');
        })()), content: true)->invoke('gpt-5', self::messages(), ['stream' => true]);

        $text = '';
        foreach ($result->asTextStream() as $delta) {
            self::assertSame([], $this->exporter->getSpans());
            $text .= $delta instanceof TextDelta ? $delta->getText() : $delta;
        }

        self::assertSame('Hello', $text);
        $attributes = $this->span('chat gpt-5')->getAttributes();
        self::assertTrue($attributes->get('gen_ai.request.stream'));
        self::assertIsFloat($attributes->get('gen_ai.response.time_to_first_chunk'));
        self::assertStringContainsString('"Hello"', (string) $attributes->get('gen_ai.output.messages'), 'the streamed answer is recorded without reading it twice');
    }

    public function testFailureAndAnswerNobodyReads(): void
    {
        $platform = $this->platform(static fn () => throw new \DomainException('rate limited'));
        try {
            $platform->invoke('gpt-5', 'hi')->asText();
            self::fail('the exception reaches the caller');
        } catch (\DomainException) {
        }
        self::assertSame(\DomainException::class, $this->span('chat gpt-5')->getAttributes()->get('error.type'));

        $this->exporter->getStorage()->exchangeArray([]);
        $this->platform(static fn () => 'ignored')->invoke('gpt-5', 'hi');
        self::assertSame(StatusCode::STATUS_UNSET, $this->span('chat gpt-5')->getStatus()->getCode());
    }

    public function testContentIsOptIn(): void
    {
        $this->platform(static fn () => 'Sunny', content: true)->invoke('gpt-5', self::messages())->asText();

        $attributes = $this->span('chat gpt-5')->getAttributes();
        self::assertSame('[{"type":"text","content":"Be brief"}]', $attributes->get('gen_ai.system_instructions'));
        self::assertSame('[{"role":"user","parts":[{"type":"text","content":"Weather in Belgrade?"}]}]', $attributes->get('gen_ai.input.messages'));
        self::assertStringContainsString('"Sunny"', (string) $attributes->get('gen_ai.output.messages'));
    }

    public function testContentExclusionsAlsoApplyToToolCallsInConversationHistory(): void
    {
        $recorder = new ContentRecorder(excluded: ['tool_arguments', 'tool_results', 'system_instructions', 'reasoning']);
        $tool = new ToolCall('one', 'weather', ['city' => 'private']);
        $call = new ToolCallResult([$tool]);
        $messages = new MessageBag(
            Message::forSystem('private'),
            Message::ofUser('weather'),
            Message::ofAssistant(new Thinking('private'), $call),
            Message::ofToolCall($tool, 'private'),
        );
        $input = $recorder->input($messages);
        self::assertArrayNotHasKey('gen_ai.system_instructions', $input);
        self::assertStringNotContainsString('private', $input['gen_ai.input.messages']);
        self::assertStringContainsString('weather', $input['gen_ai.input.messages']);
        self::assertStringNotContainsString('private', $recorder->output($call, null)['gen_ai.output.messages']);
        $recorder = new ContentRecorder(excluded: ['input_messages', 'output_messages']);
        self::assertSame([], $recorder->input('private'));
        self::assertSame([], $recorder->output(new TextResult('private'), null));
        self::assertSame('{"password":"REDACTED"}', $recorder->value(['password' => 'private']));
    }

    public function testExcludedRouteOverridesAuthorizedDiagnosticsForDeferredResult(): void
    {
        $stack = new RequestStack();
        $stack->push(new Request(attributes: ['_route' => 'private']));
        $policy = new ContentPolicy($stack, ['private'], []);
        $platform = new TracedPlatform(MockPlatformFactory::createPlatform(static fn () => 'answer'), 'openai', policy: $policy);
        $root = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = MainSpan::contextFor($root)->activate();
        (new Capture(false, false, new ContentRecorder(), 0))->attach($root);
        try {
            $result = $platform->invoke('gpt-5', self::messages());
            $stack->pop();
            self::assertSame('answer', $result->asText());
            $attributes = $this->span('chat gpt-5')->getAttributes();
            self::assertNull($attributes->get('gen_ai.input.messages'));
            self::assertNull($attributes->get('gen_ai.output.messages'));
            self::assertNull($attributes->get('gen_ai.system_instructions'));
            self::assertSame('gpt-5', $attributes->get('gen_ai.request.model'));
            $platform->invoke('allowed', 'question')->asText();
            self::assertStringContainsString('answer', $this->span('chat allowed')->getAttributes()->get('gen_ai.output.messages'));
        } finally {
            Capture::detach($root);
            $scope->detach();
            $root->end();
        }
    }

    public function testPositiveSelectionGatesBothRequestAndDeferredResponseContent(): void
    {
        $stack = new RequestStack();
        $policy = new ContentPolicy($stack, ['private_*'], [], ['*_assist']);
        $platform = new TracedPlatform(MockPlatformFactory::createPlatform(static fn () => 'answer'), 'openai', content: new ContentRecorder(), policy: $policy);
        foreach (['public_assist' => true, 'private_assist' => false, 'other' => false] as $route => $expected) {
            $stack->push(new Request(attributes: ['_route' => $route]));
            $result = $platform->invoke($route, 'question');
            $stack->pop();
            self::assertSame('answer', $result->asText());
            $attributes = $this->span('chat '.$route)->getAttributes();
            self::assertSame($expected, null !== $attributes->get('gen_ai.input.messages'));
            self::assertSame($expected, null !== $attributes->get('gen_ai.output.messages'));
            self::assertSame($route, $attributes->get('gen_ai.request.model'));
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function executors(): iterable
    {
        yield 'one tool after the other' => [false];
        yield 'tools in Fibers' => [true];
    }

    #[DataProvider('executors')]
    public function testAgentWithTools(bool $fibers): void
    {
        $answers = [new ToolCallResult([new ToolCall('c1', 'weather', ['city' => 'Belgrade']), new ToolCall('c2', 'weather', ['city' => 'nowhere'])]), 'Sunny'];
        $platform = $this->platform(static function () use (&$answers) {
            return array_shift($answers);
        });
        $factory = (new MemoryToolFactory())->addTool(WeatherTool::class, 'weather', 'Tells the weather');
        $toolbox = new TracedToolbox(new \Symfony\AI\Agent\Toolbox\FaultTolerantToolbox(new Toolbox([new WeatherTool()], $factory)), 'assistant');
        $agent = new TracedAgent(new Agent($platform, 'gpt-5', name: 'assistant', toolbox: $toolbox, toolExecutor: $fibers ? new FiberToolExecutor($toolbox) : null));

        self::assertSame('Sunny', $agent->call('Weather in Belgrade?')->getContent());

        $run = $this->span('invoke_agent assistant');
        $parents = [];
        foreach ($this->exporter->getSpans() as $span) {
            $parents[$span->getName()][] = $span->getParentSpanId();
        }
        self::assertSame([$run->getSpanId(), $run->getSpanId()], $parents['chat gpt-5']);
        self::assertSame([$run->getSpanId(), $run->getSpanId()], $parents['execute_tool weather']);
        self::assertContains($this->span('execute_tool weather')->getSpanId(), $parents['weather lookup'], 'what a tool does is inside its span');
        self::assertSame('c1', $this->span('execute_tool weather')->getAttributes()->get('gen_ai.tool.call.id'));
        self::assertNull(Context::storage()->scope());
    }

    public function testMetrics(): void
    {
        $answer = self::answer(new TextResult('ok'), new TokenUsage(promptTokens: 100, completionTokens: 7, model: 'gpt-5-2026-08'));
        $this->platform(static fn () => $answer, metrics: new GenAiMetrics('test'), traced: false)->invoke('gpt-5', 'hi')->asText();

        self::assertSame([], $this->exporter->getSpans());
        $metrics = $this->collectMetrics();
        $expected = ['gen_ai.operation.name' => 'chat', 'gen_ai.provider.name' => 'openai', 'gen_ai.request.model' => 'gpt-5', 'gen_ai.response.model' => 'gpt-5-2026-08'];

        $spent = [...$metrics['gen_ai.client.inference.usage.input_tokens']->data->dataPoints][0];
        self::assertSame(100, $spent->value);
        self::assertEquals($expected + ['gen_ai.token.modality' => 'unknown'], $spent->attributes->toArray());
        self::assertSame(7, [...$metrics['gen_ai.client.inference.operation.output_tokens']->data->dataPoints][0]->sum);
        self::assertEquals($expected, [...$metrics['gen_ai.client.inference.duration']->data->dataPoints][0]->attributes->toArray());
    }

    public function testOperationAndProviderNames(): void
    {
        $platform = $this->createStub(PlatformInterface::class);
        self::assertSame('embeddings', GenAi::operationName(new Model('e', [Capability::INPUT_TEXT, Capability::EMBEDDINGS]), $platform));
        self::assertSame('generate_content', GenAi::operationName(new Model('i', [Capability::TEXT_TO_IMAGE]), $platform));
        self::assertSame('aws.bedrock', GenAi::providerName('bedrock.eu'));
        self::assertSame('mistral', GenAi::providerName('mistral'));
        self::assertSame('gpt-5', GenAi::modelName('gpt-5?temperature=0.5'));
    }

    public function testThePassDecoratesWhatAiBundleRegisters(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.tracer_name', 'test');
        $container->setParameter('open_telemetry.ai', ['traces' => true, 'metrics' => true, 'meter_name' => 'test', 'record_content' => false, 'max_content_length' => 10]);
        $container->register('ai.platform.openai', PlatformInterface::class)->addTag('ai.platform', ['name' => 'openai']);
        $container->register('ai.platform.cache.main', PlatformInterface::class)->addTag('ai.platform', ['name' => 'cache.main']);
        $container->register('ai.agent.support', Agent::class)->addTag('ai.agent', ['name' => 'support']);
        $container->register('ai.toolbox.support', Toolbox::class)->addTag('ai.toolbox', ['name' => 'support']);

        (new AiInstrumentationPass())->process($container);

        self::assertSame('openai', $container->getDefinition('ai.platform.openai.otel')->getArgument('$platformName'));
        self::assertFalse($container->hasDefinition('ai.platform.cache.main.otel'), 'a cached answer is no call of a model');
        self::assertSame(TracedAgent::class, $container->getDefinition('ai.agent.support.otel')->getClass());
        self::assertSame('support', $container->getDefinition('ai.toolbox.support.otel')->getArgument('$agentName'));
        self::assertArrayNotHasKey('$content', $container->getDefinition('ai.platform.openai.otel')->getArguments());
    }

    private function platform(\Closure $answer, string $name = 'openai', bool $content = false, ?GenAiMetrics $metrics = null, bool $traced = true): TracedPlatform
    {
        return new TracedPlatform(MockPlatformFactory::createPlatform($answer), $name, 'test', $traced, $metrics, $content ? new ContentRecorder() : null);
    }

    private static function messages(): MessageBag
    {
        return new MessageBag(Message::forSystem('Be brief'), Message::ofUser('Weather in Belgrade?'));
    }

    private static function answer(ResultInterface $result, TokenUsage $usage): ResultInterface
    {
        $result->getMetadata()->add('token_usage', $usage);
        $result->getMetadata()->add('finish_reason', new FinishReason(FinishReasonCase::STOP, 'stop'));

        return $result;
    }

    private function span(string $name): SpanDataInterface
    {
        foreach ($this->exporter->getSpans() as $span) {
            if ($span->getName() === $name) {
                return $span;
            }
        }

        self::fail(\sprintf('No "%s" span among: %s', $name, implode(', ', array_map(static fn (SpanDataInterface $span): string => $span->getName(), $this->exporter->getSpans()))));
    }
}
