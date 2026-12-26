<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Traceway\OpenTelemetryBundle as Bundle;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Bundle\HttpClientInstrumentationCheck;

/** Collect counts after decoration without keeping any service alive for the CLI. */
final class InstrumentationReportPass implements CompilerPassInterface
{
    private const COMPONENTS = [
        Bundle\EventSubscriber\OpenTelemetrySubscriber::class => 'traces.http_server',
        Bundle\EventSubscriber\ConsoleSubscriber::class => 'traces.console',
        Bundle\EventDispatcher\TraceableEventDispatcher::class => 'traces.kernel',
        Bundle\Messenger\OpenTelemetryMiddleware::class => 'traces.messenger',
        Bundle\EventSubscriber\SchedulerSubscriber::class => 'traces.scheduler',
        Bundle\Mailer\TraceableMailer::class => 'traces.mailer',
        Bundle\Mailer\TraceableTransports::class => 'traces.mailer.transports',
        Bundle\Lock\TraceableLockFactory::class => 'traces.lock',
        Bundle\RateLimiter\TraceableRateLimiterFactory::class => 'traces.rate_limiter',
        Bundle\RateLimiter\TraceableStorage::class => 'traces.rate_limiter.storage',
        Bundle\Notifier\TraceableNotifier::class => 'traces.notifier',
        Bundle\EventSubscriber\ApiPlatformSubscriber::class => 'traces.api_platform',
        Bundle\EventSubscriber\WorkflowSubscriber::class => 'traces.workflow',
        Bundle\EventSubscriber\SecuritySubscriber::class => 'traces.security',
        Bundle\Redis\TraceablePredisClient::class => 'traces.redis.predis',
        Bundle\Doctrine\Middleware\TraceableMiddleware::class => 'traces.doctrine',
        Bundle\Cache\TraceableCachePool::class => 'traces.cache',
        Bundle\Cache\TraceableTagAwareCachePool::class => 'traces.cache',
        Bundle\Cache\TraceableNamespacedCachePool::class => 'traces.cache',
        Bundle\Cache\TraceableNamespacedTagAwareCachePool::class => 'traces.cache',
        Bundle\Twig\OpenTelemetryTwigExtension::class => 'traces.twig',
        Bundle\Ai\TracedPlatform::class => 'ai.platform',
        Bundle\Ai\TracedAgent::class => 'ai.agent',
        Bundle\Ai\TracedToolbox::class => 'ai.toolbox',
        Bundle\Diagnostics\DiagnosticsSubscriber::class => 'diagnostics',
        Bundle\EventSubscriber\OpenTelemetryMetricsSubscriber::class => 'metrics.http_server',
        Bundle\HttpClient\MeteredHttpClient::class => 'metrics.http_client',
        Bundle\Messenger\OpenTelemetryMetricsMiddleware::class => 'metrics.messenger',
        Bundle\Messenger\WorkerMetrics::class => 'metrics.messenger.worker',
        Bundle\Doctrine\Middleware\MeteredMiddleware::class => 'metrics.doctrine',
        Bundle\Mailer\MeteredTransports::class => 'metrics.mailer',
        Bundle\Monolog\TraceContextProcessor::class => 'logs.correlation',
        Bundle\Monolog\OtelLogHandler::class => 'logs.export',
    ];

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition('open_telemetry.command.debug_instrumentation')) {
            return;
        }

        $counts = array_fill_keys(self::COMPONENTS, 0);
        $counts['traces.redis.native'] = \count($container->findTaggedServiceIds('open_telemetry.redis.native'));
        foreach ($container->getDefinitions() as $definition) {
            $component = self::COMPONENTS[$definition->getClass() ?? ''] ?? null;
            if (null !== $component && !$definition->isAbstract()) {
                ++$counts[$component];
            }
        }

        foreach (['symfony', 'psr18', 'guzzle'] as $family) {
            $parameter = HttpClientInstrumentationCheck::PARAMETER_PREFIX.$family;
            $clients = $container->hasParameter($parameter) ? $container->getParameter($parameter) : [];
            $counts['traces.http_client.'.$family] = \is_array($clients) ? \count($clients) : 0;
        }
        ksort($counts);
        $container->getDefinition('open_telemetry.command.debug_instrumentation')->setArgument(0, $counts);
    }
}
