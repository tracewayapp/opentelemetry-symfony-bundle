<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Messenger;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Scheduler\Messenger\ServiceCallMessage;
use Traceway\OpenTelemetryBundle\Messenger\ScheduledRun;

final class ScheduledRunTest extends TestCase
{
    #[DataProvider('messages')]
    public function testTaskName(object $message, string $expected): void
    {
        self::assertSame($expected, ScheduledRun::taskName($message));
    }

    /** @return iterable<string, array{object, string}> */
    public static function messages(): iterable
    {
        yield 'own message' => [new \stdClass(), 'stdClass'];
        yield 'invokable service' => [new ServiceCallMessage('App\Task\SyncStock'), 'SyncStock'];
        yield 'service method' => [new ServiceCallMessage('App\Task\Reports', 'monthly'), 'Reports::monthly'];
        yield 'command without its arguments' => [new RunCommandMessage('app:sync --token=secret'), 'app:sync'];
        yield 'redispatched' => [new RedispatchMessage(new Envelope(new \stdClass()), 'async'), 'stdClass'];
    }
}
