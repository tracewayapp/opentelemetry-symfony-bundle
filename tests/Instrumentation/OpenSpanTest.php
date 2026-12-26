<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Instrumentation;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class OpenSpanTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        OpenSpan::closeAll();
        $this->tearDownOTel();
    }

    public function testEndedSpanReleasesItsContextWithoutWaitingForCycleCollection(): void
    {
        $open = OpenSpan::activate($this, $this->span('short operation'));
        $reference = \WeakReference::create($open);
        $open->end();
        unset($open);

        self::assertNull($reference->get());
    }

    public function testClosingASpanFirstClosesWhatIsStillActiveInside(): void
    {
        $outer = OpenSpan::activate($this, $this->span('outer'));
        OpenSpan::activate($this, $this->span('middle'));
        OpenSpan::activate($this, $this->span('template'), abandonedMessage: 'did not complete');

        $outer->end();

        self::assertSame(['template', 'middle', 'outer'], $this->names());
        self::assertSame(StatusCode::STATUS_ERROR, $this->exporter->getSpans()[0]->getStatus()->getCode());
        self::assertSame(StatusCode::STATUS_UNSET, $this->exporter->getSpans()[1]->getStatus()->getCode());
        self::assertNull(Context::storage()->scope());
    }

    public function testASpanOpenedElsewhereIsLeftAlone(): void
    {
        $first = OpenSpan::activate($this, $this->span('first'));
        $fiber = new \Fiber(function (): void {
            $root = Context::getRoot()->activate();
            $open = OpenSpan::activate($this, $this->span('other fiber'));
            \Fiber::suspend();
            $open->end();
            $root->detach();
        });
        $fiber->start();

        $first->end();
        self::assertSame(['first'], $this->names());

        $fiber->resume();
        self::assertSame(['first', 'other fiber'], $this->names());
    }

    public function testCloseAbandonedKeepsWorkInProgress(): void
    {
        $request = OpenSpan::activate($this, $this->span('request'));
        $step = OpenSpan::activate($this, $this->span('step'));
        OpenSpan::activate($this, $this->span('template'), abandonedMessage: 'did not complete');

        $request->closeAbandoned();

        self::assertSame(['template'], $this->names());
        $step->end();
        $request->end();
    }

    public function testAnAbandonedSpanFailsWithTheExceptionThatSkippedItsEnd(): void
    {
        $request = OpenSpan::activate($this, $this->span('request'));
        OpenSpan::activate($this, $this->span('template'), abandonedMessage: 'did not complete');

        $request->closeAbandoned(new \DomainException('boom'));

        $template = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_ERROR, $template->getStatus()->getCode());
        self::assertSame('DomainException', $template->getAttributes()->get('error.type'));
        $request->end();
    }

    public function testAnAbandonedSpanFailsWithOtherWhenNoExceptionIsKnown(): void
    {
        $request = OpenSpan::activate($this, $this->span('request'));
        OpenSpan::activate($this, $this->span('template'), abandonedMessage: 'did not complete');

        $request->end();

        self::assertSame('_OTHER', $this->exporter->getSpans()[0]->getAttributes()->get('error.type'), 'Semantic conventions ask for error.type on every span that fails.');
    }

    public function testDrainOnlyEndsTheOwnersSpans(): void
    {
        $other = new \stdClass();
        $kept = OpenSpan::activate($other, $this->span('kept'));
        OpenSpan::activate($this, $this->span('drained'));

        OpenSpan::drain($this);

        self::assertSame(['drained'], $this->names());
        $kept->end();
    }

    public function testAForgottenSpanEndsAtTheTimeItsOwnerRecorded(): void
    {
        $open = OpenSpan::activate($this, $this->span('request'));
        $open->detach();
        $open->endTimestamp = $this->clock() + 5_000;
        usleep(1000);

        OpenSpan::closeAll();

        self::assertSame($open->endTimestamp, $this->exporter->getSpans()[0]->getEndEpochNanos());
    }

    public function testEndingTwiceIsHarmless(): void
    {
        $open = OpenSpan::activate($this, $this->span('once'));
        $open->end();
        $open->end();

        self::assertSame(['once'], $this->names());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function abruptEnds(): iterable
    {
        yield 'exit' => ['exit(3);', 'Unset', ''];
        yield 'out of memory' => ['ini_set("memory_limit", "32M"); $a = []; while (true) { $a[] = str_repeat("x", 1 << 20); }', 'Error', 'E_ERROR'];
        // Small allocations leave too little room to autoload the recovery code at shutdown.
        yield 'out of memory in small allocations' => ['ini_set("memory_limit", "32M"); $a = []; while (true) { $a[] = str_repeat("x", 1024); }', 'Error', 'E_ERROR'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('abruptEnds')]
    public function testAnAbruptEndExportsTheSpanWhenPhpRunsShutdownHandlers(string $code, string $status, string $errorType): void
    {
        if (!class_exists(Process::class)) {
            self::markTestSkipped('symfony/process is required.');
        }

        // The SDK registers its shutdown handler first, as it does when it is autoloaded.
        $script = '<?php require '.var_export(\dirname(__DIR__, 2).'/vendor/autoload.php', true).';
            $exporter = new class implements OpenTelemetry\SDK\Trace\SpanExporterInterface {
                public function export(iterable $batch, ?OpenTelemetry\SDK\Common\Future\CancellationInterface $c = null): OpenTelemetry\SDK\Common\Future\FutureInterface { foreach ($batch as $s) { fwrite(STDOUT, "SPAN ".$s->getName()."|".$s->getStatus()->getCode()."|".$s->getAttributes()->get("error.type")."\n"); } return new OpenTelemetry\SDK\Common\Future\CompletedFuture(true); }
                public function shutdown(?OpenTelemetry\SDK\Common\Future\CancellationInterface $c = null): bool { return true; }
                public function forceFlush(?OpenTelemetry\SDK\Common\Future\CancellationInterface $c = null): bool { return true; }
            };
            $provider = new OpenTelemetry\SDK\Trace\TracerProvider(new OpenTelemetry\SDK\Trace\SpanProcessor\BatchSpanProcessor($exporter, OpenTelemetry\API\Common\Time\Clock::getDefault()));
            OpenTelemetry\SDK\Common\Util\ShutdownHandler::register($provider->shutdown(...));
            Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan::activate(new stdClass(), $provider->getTracer("t")->spanBuilder("job")->startSpan());
            '.$code;
        $file = tempnam(sys_get_temp_dir(), 'otel');
        file_put_contents($file, $script);

        try {
            $process = new Process([\PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', $file]);
            $process->run();
            if ('E_ERROR' === $errorType && \PHP_VERSION_ID < 80200 && self::exitsBeforeShutdownOnMemoryExhaustion()) {
                self::assertSame(1, $process->getExitCode(), $process->getErrorOutput());
                self::assertSame('', $process->getOutput());
                self::assertStringContainsString('Fatal error: Allowed memory size of 33554432 bytes exhausted', $process->getErrorOutput());
                self::assertStringContainsString('in '.$file.' on line ', $process->getErrorOutput());

                return;
            }

            self::assertStringContainsString("SPAN job|$status|$errorType\n", $process->getOutput(), $process->getErrorOutput());
        } finally {
            unlink($file);
        }
    }

    private static function exitsBeforeShutdownOnMemoryExhaustion(): bool
    {
        // Some PHP 8.1 builds include the October 2026 backport that exits immediately on OOM.
        // Probe PHP alone, leaving enough free memory for the callback on builds that run it.
        $probe = new Process([\PHP_BINARY, '-d', 'memory_limit=32M', '-d', 'display_errors=0', '-d', 'log_errors=0', '-r',
            'register_shutdown_function(static function () { echo "shutdown"; }); str_repeat("x", 64 << 20);',
        ]);
        $probe->run();

        return 1 === $probe->getExitCode()
            && '' === $probe->getOutput()
            && str_contains($probe->getErrorOutput(), 'Fatal error: Allowed memory size of 33554432 bytes exhausted');
    }

    private function clock(): int
    {
        return \OpenTelemetry\API\Common\Time\Clock::getDefault()->now();
    }

    /** @param non-empty-string $name */
    private function span(string $name): SpanInterface
    {
        return Globals::tracerProvider()->getTracer('test')->spanBuilder($name)->startSpan();
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_map(static fn (SpanDataInterface $span): string => $span->getName(), $this->exporter->getSpans());
    }

    public function testScopesTheApplicationForgotDoNotOutliveTheSpan(): void
    {
        $request = OpenSpan::activate($this, $this->span('request'));
        $forgotten = $this->span('manual')->activate();
        $request->end();

        self::assertNull(Context::storage()->scope(), 'the next request of a worker starts from a clean context');
        @$forgotten->detach();
    }

    public function testASpanOfAFiberMayOutliveTheSpanItWasStartedIn(): void
    {
        $request = OpenSpan::activate($this, $this->span('request'));
        $context = Context::getCurrent();
        $fiber = new \Fiber(function () use ($context): void {
            $scope = $context->activate();
            $background = OpenSpan::activate($this, $this->span('background'));
            \Fiber::suspend();
            $background->end();
            $scope->detach();
        });
        $fiber->start();

        $request->end();
        self::assertSame(['request'], $this->names());

        $fiber->resume();
        self::assertSame(['request', 'background'], $this->names());
    }

    public function testAPendingFailureIsKeptWhenTheOwnerIsNotCalledBack(): void
    {
        OpenSpan::activate($this, $this->span('request'))->failure = new \DomainException('the error page failed too');
        OpenSpan::drain($this);

        self::assertSame(StatusCode::STATUS_ERROR, $this->exporter->getSpans()[0]->getStatus()->getCode());
        self::assertSame(\DomainException::class, $this->exporter->getSpans()[0]->getAttributes()->get('error.type'));
    }
}
