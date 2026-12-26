<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Messenger;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Process\Messenger\RunProcessMessage;
use Symfony\Component\Process\Process;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Traceway\OpenTelemetryBundle\Util\ClassName;

/**
 * @internal
 */
final class ScheduledRun
{
    /** AddScheduleMessengerPass names the transport of a schedule after it. */
    private const TRANSPORT_PREFIX = 'scheduler_';

    private const REDISPATCH_STAMP = 'Symfony\Component\Messenger\Stamp\RedispatchStamp';

    /** False for a scheduled message redispatched to another transport, which keeps its ScheduledStamp. */
    public static function isDirect(Envelope $envelope): bool
    {
        $scheduled = $envelope->last(ScheduledStamp::class);

        return $scheduled instanceof ScheduledStamp
            && self::isScheduleTransport($envelope->last(ReceivedStamp::class)?->getTransportName(), $scheduled->messageContext->name);
    }

    /** True for every message of a schedule with messenger routing (Symfony 8.2): whether a sender takes it is known when it is sent. */
    public static function isForwarded(Envelope $envelope): bool
    {
        return isset($envelope->all()[self::REDISPATCH_STAMP]);
    }

    public static function isScheduleTransport(?string $transportName, string $scheduleName): bool
    {
        return self::TRANSPORT_PREFIX.$scheduleName === $transportName;
    }

    /** What runs, where the message class only says how: #[AsCronTask] makes every service a ServiceCallMessage. */
    public static function taskName(object $message): string
    {
        if ($message instanceof RedispatchMessage) {
            $message = $message->envelope instanceof Envelope ? $message->envelope->getMessage() : $message->envelope;
        }

        if ($message instanceof ServiceCallMessage) {
            $service = ClassName::short($message->getServiceId());

            return '__invoke' === $message->getMethod() ? $service : $service.'::'.$message->getMethod();
        }

        if ($message instanceof RunCommandMessage) {
            // The command only: its arguments may hold secrets.
            $command = strtok(trim($message->input), " \t\n");

            return false === $command ? ClassName::short($message::class) : trim($command, '\'"');
        }

        return ClassName::short($message::class);
    }

    /**
     * Command lines the exceptions of these messages quote, with every argument in clear.
     *
     * @return array<string, string> command line => what may be recorded in its place
     */
    public static function commandLines(object $message): array
    {
        if ($message instanceof RedispatchMessage) {
            $message = $message->envelope instanceof Envelope ? $message->envelope->getMessage() : $message->envelope;
        }

        return match (true) {
            $message instanceof RunCommandMessage => [$message->input => self::taskName($message)],
            $message instanceof RunProcessMessage => [$message->commandLine ?? (new Process(array_filter($message->command, \is_string(...))))->getCommandLine() => 'REDACTED'],
            default => [],
        };
    }
}
