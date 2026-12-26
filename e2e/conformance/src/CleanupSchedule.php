<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Conformance;

use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

final class CleanupSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(RecurringMessage::every('1 second', new Cleanup()));
    }
}
