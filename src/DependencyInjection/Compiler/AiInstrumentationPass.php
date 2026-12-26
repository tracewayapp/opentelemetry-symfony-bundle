<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\AI\Agent\Execution\ExecutionInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Traceway\OpenTelemetryBundle\Ai\ContentRecorder;
use Traceway\OpenTelemetryBundle\Ai\GenAiMetrics;
use Traceway\OpenTelemetryBundle\Ai\TracedAgent;
use Traceway\OpenTelemetryBundle\Ai\TracedPlatform;
use Traceway\OpenTelemetryBundle\Ai\TracedToolbox;

/**
 * Decorates the platforms, agents and toolboxes AiBundle registers.
 */
final class AiInstrumentationPass implements CompilerPassInterface
{
    /** Platforms that hand the call to another one, which has a span of its own. */
    private const FORWARDING_PLATFORMS = ['cache', 'failover'];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasParameter('open_telemetry.ai') || !class_exists(DeferredResult::class) || !(new \ReflectionClass(DeferredResult::class))->hasMethod('onConvert')) {
            return;
        }

        /** @var array{traces: bool, metrics: bool, meter_name: string, record_content: bool, max_content_length: int, excluded_content?: list<string>} $config */
        $config = $container->getParameter('open_telemetry.ai');
        if (!$config['traces'] && !$config['metrics']) {
            return;
        }

        $shared = ['$tracerName' => $container->getParameter('open_telemetry.tracer_name'), '$isTraced' => $config['traces']];
        if ($config['metrics']) {
            $container->setDefinition('open_telemetry.ai.metrics', (new Definition(GenAiMetrics::class, [$config['meter_name']]))->addTag('kernel.reset', ['method' => 'reset']));
            $shared['$metrics'] = new Reference('open_telemetry.ai.metrics');
        }
        if ($container->hasDefinition('open_telemetry.ai.content_policy')) {
            $shared['$policy'] = new Reference('open_telemetry.ai.content_policy');
        }
        $content = $config['record_content'] ? ['$content' => new Definition(ContentRecorder::class, [$config['max_content_length'], $config['excluded_content'] ?? []])] : [];

        foreach ($container->findTaggedServiceIds('ai.platform') as $id => $tags) {
            $name = self::name($tags, $id);
            if (!\in_array(explode('.', $name, 2)[0], self::FORWARDING_PLATFORMS, true)) {
                $this->decorate($container, $id, new Definition(TracedPlatform::class), ['$platformName' => $name] + $shared + $content, '$platform');
            }
        }

        if (!interface_exists(ExecutionInterface::class)) {
            return;
        }

        foreach (array_keys($container->findTaggedServiceIds('ai.agent')) as $id) {
            $this->decorate($container, $id, new Definition(TracedAgent::class), $shared, '$agent');
        }

        foreach ($container->findTaggedServiceIds('ai.toolbox') as $id => $tags) {
            $this->decorate($container, $id, new Definition(TracedToolbox::class), ['$agentName' => self::name($tags, $id)] + $shared + $content, '$toolbox');
        }
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function decorate(ContainerBuilder $container, string $id, Definition $decorator, array $arguments, string $innerArgument): void
    {
        $decorator->setDecoratedService($id, $id.'.otel.inner');
        $decorator->setArguments([$innerArgument => new Reference($id.'.otel.inner')] + $arguments);
        $decorator->addTag('kernel.reset', ['method' => 'reset']);

        $container->setDefinition($id.'.otel', $decorator);
    }

    /**
     * @param array<mixed> $tags
     */
    private static function name(array $tags, string $id): string
    {
        $tag = $tags[0] ?? null;
        $name = \is_array($tag) ? $tag['name'] ?? null : null;

        return \is_string($name) && '' !== $name ? $name : $id;
    }
}
