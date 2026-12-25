<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/** @internal Flushes once each time a Messenger worker runs out of messages; busy ones are left to the batch processor. */
trait FlushesIdleWorkerTrait
{
    private bool $workerWasBusy = true;

    abstract public function flush(): void;

    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        if (!$event->isWorkerIdle()) {
            $this->workerWasBusy = true;

            return;
        }

        if ($this->workerWasBusy) {
            $this->workerWasBusy = false;
            $this->flush();
        }
    }
}
