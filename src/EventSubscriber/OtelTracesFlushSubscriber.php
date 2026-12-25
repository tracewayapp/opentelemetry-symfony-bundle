<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Trace\TracerProviderInterface as SdkTracerProviderInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/** Exports finished spans after the response, since the SDK would do it during a later request of a worker. */
final class OtelTracesFlushSubscriber implements EventSubscriberInterface
{
    use FlushesIdleWorkerTrait;

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        // After the request and command spans have ended.
        $events = [KernelEvents::TERMINATE => ['flush', -2048]];

        if (class_exists(ConsoleEvents::class)) {
            $events[ConsoleEvents::TERMINATE] = ['flush', -2048];
        }

        if (class_exists(WorkerRunningEvent::class)) {
            // Ahead of Symfony's PostgreSQL listener, which waits up to a minute for the next message.
            $events[WorkerRunningEvent::class] = ['onWorkerRunning', 64];
        }

        return $events;
    }

    public function flush(): void
    {
        try {
            $provider = Globals::tracerProvider();
            if ($provider instanceof SdkTracerProviderInterface) {
                $provider->forceFlush();
            }
        } catch (\Throwable $e) {
            error_log(\sprintf('OtelTracesFlushSubscriber: forceFlush failed: %s', $e->getMessage()));
        }
    }
}
