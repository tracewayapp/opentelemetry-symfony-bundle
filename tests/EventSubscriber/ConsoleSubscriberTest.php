<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\EventSubscriber;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\NullOutput;
use Traceway\OpenTelemetryBundle\EventSubscriber\ConsoleSubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class ConsoleSubscriberTest extends TestCase
{
    use OTelTestTrait;

    private ConsoleSubscriber $subscriber;

    protected function setUp(): void
    {
        $this->setUpOTel();
        $this->subscriber = new ConsoleSubscriber();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testLongRunningCommandSpanIsMarkedWhileActiveAndClearedOnTerminate(): void
    {
        $command = new Command('messenger:consume');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));

        self::assertTrue(LongRunningCommandSpan::isCurrent(Context::getCurrent()));

        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        self::assertFalse(
            LongRunningCommandSpan::isCurrent(Context::getCurrent()),
            'the marker unwinds with the console scope',
        );
    }

    public function testOrdinaryCommandSpanIsNotMarkedAsLongRunning(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));

        self::assertFalse(LongRunningCommandSpan::isCurrent(Context::getCurrent()));

        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));
    }

    public function testDoctorNeverExportsItsOwnSpan(): void
    {
        $command = new Command('traceway:doctor');
        $output = new NullOutput();
        foreach ([[], ['--format' => 'json'], ['--skip-network' => true], ['--production' => true]] as $options) {
            $input = new ArrayInput($options);
            $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
            $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));
        }
        self::assertCount(0, $this->exporter->getSpans());
        self::assertNull(Context::storage()->scope());
    }

    public function testDiagnosticCommandsDoNotProduceCommandSpans(): void
    {
        foreach (['traceway:test-export', 'traceway:debug:instrumentation', 'traceway:debug:config', 'traceway:setup', 'traceway:benchmark', 'traceway:debug:trace'] as $name) {
            $command = new Command($name);
            $input = new ArrayInput([]);
            $output = new NullOutput();
            $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
            $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));
            self::assertNull(Context::storage()->scope());
        }
        self::assertCount(0, $this->exporter->getSpans());
    }

    public function testSubscribedEvents(): void
    {
        $events = ConsoleSubscriber::getSubscribedEvents();

        self::assertArrayHasKey(ConsoleEvents::COMMAND, $events);
        self::assertArrayHasKey(ConsoleEvents::ERROR, $events);
        self::assertArrayHasKey(ConsoleEvents::TERMINATE, $events);
    }

    public function testCommandCreatesInternalSpan(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('app:import', $spans[0]->getName());
        self::assertSame(SpanKind::KIND_INTERNAL, $spans[0]->getKind());
    }

    public function testConsoleCommandAttribute(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame('app:import', $attributes['console.command']);
    }

    public function testExitCodeRecordedOnSpan(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame(0, $attributes['process.exit.code']);
    }

    public function testNonZeroExitCodeMarksError(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::FAILURE));

        $span = $this->exporter->getSpans()[0];
        $attributes = $span->getAttributes()->toArray();
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame(1, $attributes['process.exit.code']);
        self::assertSame('1', $attributes['error.type']);
    }

    public function testExceptionRecordedOnSpan(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();
        $exception = new \RuntimeException('Something broke');

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onError(new ConsoleErrorEvent($input, $output, $exception, $command));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::FAILURE));

        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('Something broke', $span->getStatus()->getDescription());
        self::assertSame(\RuntimeException::class, $span->getAttributes()->toArray()['error.type']);

        $events = $span->getEvents();
        self::assertNotEmpty($events);
        self::assertSame('exception', $events[0]->getName());
    }

    public function testExcludedCommandSkipsSpan(): void
    {
        $subscriber = new ConsoleSubscriber(excludedCommands: ['cache:clear']);
        $command = new Command('cache:clear');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testNonExcludedCommandStillTraced(): void
    {
        $subscriber = new ConsoleSubscriber(excludedCommands: ['cache:clear']);
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testSuccessfulCommandHasOkStatus(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
    }

    public function testOnErrorWithoutSpanIsNoop(): void
    {
        $subscriber = new ConsoleSubscriber(excludedCommands: ['cache:clear']);
        $command = new Command('cache:clear');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onError(new ConsoleErrorEvent($input, $output, new \RuntimeException('err'), $command));

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testOnTerminateWithoutSpanIsNoop(): void
    {
        $subscriber = new ConsoleSubscriber(excludedCommands: ['cache:clear']);
        $command = new Command('cache:clear');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testNullCommandFallsBackToUnknown(): void
    {
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent(null, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent(new Command('list'), $input, $output, Command::SUCCESS));

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('<unknown>', $spans[0]->getName());
    }

    public function testCustomTracerName(): void
    {
        $subscriber = new ConsoleSubscriber(tracerName: 'my-custom-tracer');
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('app:import', $spans[0]->getName());
        self::assertSame('my-custom-tracer', $spans[0]->getInstrumentationScope()->getName());
    }

    public function testInvalidExitCodeMarksError(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, 255));

        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame(255, $span->getAttributes()->toArray()['process.exit.code']);
    }

    public function testDestructorEndsSpanWhenTerminateNeverFires(): void
    {
        $command = new Command('app:crash');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $subscriber = new ConsoleSubscriber();
        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));

        // Simulate the subscriber being garbage-collected without onTerminate
        unset($subscriber);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('app:crash', $spans[0]->getName());
    }

    public function testCommandArgsKeepNamesAndRedactValues(): void
    {
        $args = $this->recordedArgs(['bin/console', 'app:import', 'customers.csv', '--password=hunter2', '--env', 'prod', '-vv', '-psecret', '--', 'tail'], new ConsoleSubscriber());

        self::assertSame(['bin/console', 'app:import', 'REDACTED', '--password=REDACTED', '--env', 'REDACTED', '-vv', '-pREDACTED', '--', 'REDACTED'], $args);
    }

    public function testCommandArgsRecordedVerbatimWhenEnabled(): void
    {
        $argv = ['bin/console', 'app:import', '--limit=10'];

        self::assertSame($argv, $this->recordedArgs($argv, new ConsoleSubscriber(recordArguments: true)));
    }

    public function testACommandRunFromCodeReportsItsOwnArguments(): void
    {
        $argv = ['bin/console', 'messenger:consume', 'scheduler_main'];

        self::assertSame(['app:import', '--name=a b'], $this->recordedArgs($argv, new ConsoleSubscriber(recordArguments: true), new StringInput("app:import --name='a b'")));
        $this->exporter->getStorage()->exchangeArray([]);
        self::assertSame(["it's", '--name=a "b"'], $this->recordedArgs($argv, new ConsoleSubscriber(recordArguments: true), new ArrayInput(['who' => "it's", '--name' => 'a "b"'])));
    }

    /**
     * @param list<string> $argv
     */
    private function recordedArgs(array $argv, ConsoleSubscriber $subscriber, ?InputInterface $input = null): mixed
    {
        $original = $_SERVER['argv'];
        $_SERVER['argv'] = $argv;
        $input ??= new ArgvInput();
        $command = new Command('app:import');

        try {
            $subscriber->onCommand(new ConsoleCommandEvent($command, $input, new NullOutput()));
            $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, new NullOutput(), Command::SUCCESS));
        } finally {
            $_SERVER['argv'] = $original;
        }

        return $this->exporter->getSpans()[0]->getAttributes()->get('process.command_args');
    }

    public function testRequiredProcessAttributesRecorded(): void
    {
        $command = new Command('app:import');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $attributes = $this->exporter->getSpans()[0]->getAttributes()->toArray();
        self::assertSame(basename(\PHP_BINARY), $attributes['process.executable.name']);
        self::assertSame(getmypid(), $attributes['process.pid']);
    }

    public function testDiscardedCommandClosesItsScopeWithoutTerminate(): void
    {
        $command = new Command('app:aborted');
        $reference = \WeakReference::create($command);
        $this->subscriber->onCommand(new ConsoleCommandEvent($command, new ArrayInput([]), new NullOutput()));
        unset($command);
        gc_collect_cycles();

        self::assertNull($reference->get());
        self::assertNull(Context::storage()->scope());
        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testResetDoesNotDrainActiveSpans(): void
    {
        $command = new Command('app:long-running');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));

        // Simulate Symfony's services_resetter calling reset() between messages
        $this->subscriber->reset();

        // Span must NOT be exported yet — the command is still running
        self::assertEmpty($this->exporter->getSpans());

        // onTerminate should still work after reset
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('app:long-running', $spans[0]->getName());
    }

    /**
     * Proves the fix for issue #9: after reset(), the console span's scope
     * must stay active so that child spans (e.g. DBAL polling queries) attach
     * as children instead of becoming orphaned root spans.
     */
    public function testResetPreservesScopeForChildSpans(): void
    {
        $command = new Command('messenger:consume');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        // Exclude nothing — we want the console span active for this test
        $subscriber = new ConsoleSubscriber(excludedCommands: []);

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));

        // Simulate reset() called by services_resetter between messages
        $subscriber->reset();

        // Create a child span (simulates a DBAL polling query after reset)
        $tracer = Globals::tracerProvider()->getTracer('test');
        $childSpan = $tracer->spanBuilder('SELECT 1')->startSpan();
        $childSpan->end();

        // End the console span
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);

        // Child span (SELECT 1) was exported first (ended first)
        $child = $spans[0];
        // Parent span (messenger:consume) was exported second
        $parent = $spans[1];

        self::assertSame('SELECT 1', $child->getName());
        self::assertSame('messenger:consume', $parent->getName());

        // The child's parent must be the console span — NOT orphaned
        self::assertSame(
            $parent->getContext()->getSpanId(),
            $child->getParentSpanId(),
            'After reset(), child spans must still attach to the console span — not be orphaned root spans'
        );
    }

    public function testSpanCleanedUpAfterTerminate(): void
    {
        $command = new Command('app:first');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        $command2 = new Command('app:second');
        $this->subscriber->onCommand(new ConsoleCommandEvent($command2, $input, $output));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command2, $input, $output, Command::SUCCESS));

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertSame('app:first', $spans[0]->getName());
        self::assertSame('app:second', $spans[1]->getName());
    }

    public function testRerunningTheSameCommandInstanceEndsThePreviousSpan(): void
    {
        $command = new Command('app:sync');
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        self::assertCount(1, $this->exporter->getSpans(), 'the first run is ended when the instance runs again');

        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));

        self::assertCount(2, $this->exporter->getSpans());
        self::assertNull(Context::storage()->scope(), 'no scope is left behind');
    }

    public function testInputStringIsTheCommandArgsWhenThereIsNoArgv(): void
    {
        $argv = $_SERVER['argv'];
        unset($_SERVER['argv']);
        $command = new Command('app:import');
        $input = new ArrayInput(['--limit' => '10']);
        $output = new NullOutput();

        try {
            $this->subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
            $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, Command::SUCCESS));
        } finally {
            $_SERVER['argv'] = $argv;
        }

        self::assertSame(['--limit=REDACTED'], $this->exporter->getSpans()[0]->getAttributes()->get('process.command_args'));
    }

    public function testErrorAndExitCodeOnAnOrphanSpanWithoutACommand(): void
    {
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent(null, $input, $output));
        $this->subscriber->onError(new ConsoleErrorEvent($input, $output, new \RuntimeException('no such command'), null));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent(new Command('list'), $input, $output, 1));

        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame(\RuntimeException::class, $span->getAttributes()->get('error.type'), 'the recorded exception wins over the exit code');
        self::assertSame(1, $span->getAttributes()->get('process.exit.code'));
    }

    public function testASecondOrphanEndsTheFirst(): void
    {
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $this->subscriber->onCommand(new ConsoleCommandEvent(null, $input, $output));
        $this->subscriber->onCommand(new ConsoleCommandEvent(null, $input, $output));
        self::assertCount(1, $this->exporter->getSpans());

        $this->subscriber->onTerminate(new ConsoleTerminateEvent(new Command('list'), $input, $output, Command::SUCCESS));
        self::assertCount(2, $this->exporter->getSpans());
        self::assertNull(Context::storage()->scope());
    }

    public function testDestructorEndsALiveOrphanSpan(): void
    {
        $subscriber = new ConsoleSubscriber();
        $subscriber->onCommand(new ConsoleCommandEvent(null, new ArrayInput([]), new NullOutput()));

        unset($subscriber);
        gc_collect_cycles();

        self::assertCount(1, $this->exporter->getSpans());
        self::assertNull(Context::storage()->scope());
    }

    public function testInputThatCannotBecomeAStringDoesNotBreakTheCommand(): void
    {
        $input = new ArrayInput(['command' => 'app:import', 'since' => new \DateTimeImmutable(), 'until' => null]);
        $this->subscriber->onCommand(new ConsoleCommandEvent($command = new Command('app:import'), $input, new NullOutput()));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, new NullOutput(), Command::SUCCESS));

        self::assertSame(['app:import'], $this->exporter->getSpans()[0]->getAttributes()->get('process.command_args'));
    }

    public function testArgumentsAfterADoubleDashAreNotTakenForOptions(): void
    {
        $input = new StringInput('app:login --verbose -- --S3cr3t');
        $this->subscriber->onCommand(new ConsoleCommandEvent($command = new Command('app:login'), $input, new NullOutput()));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, new NullOutput(), Command::SUCCESS));

        self::assertSame(['app:login', '--verbose', '--', 'REDACTED'], $this->exporter->getSpans()[0]->getAttributes()->get('process.command_args'));
    }

    public function testQuotedValueOfAShortOptionIsNotSplit(): void
    {
        if (!method_exists(StringInput::class, 'getRawTokens')) {
            self::markTestSkipped('Symfony 7.1 gives the tokens.');
        }

        $input = new StringInput('app:login "-pfirst --S3cr3t"');
        $this->subscriber->onCommand(new ConsoleCommandEvent($command = new Command('app:login'), $input, new NullOutput()));
        $this->subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, new NullOutput(), Command::SUCCESS));

        self::assertSame(['app:login', '-pREDACTED'], $this->exporter->getSpans()[0]->getAttributes()->get('process.command_args'));
    }
}
