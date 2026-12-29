<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Diagnostics;

use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Traceway\OpenTelemetryBundle\Diagnostics\DiagnosticsSubscriber;
use Traceway\OpenTelemetryBundle\Diagnostics\RequestProfile;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Profiling\ProfileDelivery;
use Traceway\OpenTelemetryBundle\Profiling\ProfileTransportInterface;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Tests\Profiling\Fixtures\ProfileCollector;

#[RequiresPhpExtension('excimer')]
#[RequiresPhpExtension('curl')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RequestProfileTest extends TestCase
{
    use OTelTestTrait;

    private const PROFILING = [
        'enabled' => true, 'endpoint' => 'https://profiles.invalid/path/', 'application' => 'orders api',
        'request_rate' => 1.0, 'clock' => 'wall', 'frequency' => 500, 'max_depth' => 12,
        'max_samples' => 1, 'timeout_ms' => 75,
    ];

    /** @var list<\stdClass> */
    public static array $requests = [];
    public static int|\Throwable|null $response = 202;

    protected function setUp(): void
    {
        require __DIR__.'/Fixtures/curl.php';
        $this->setUpOTel();
        Health::configure('test');
    }

    protected function tearDown(): void
    {
        Health::configure(null);
        $this->tearDownOTel();
    }

    public function testRequestsThatFinishBeforeTheFirstSampleDoNotUpload(): void
    {
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('short')->startSpan();
        $profile = new RequestProfile(['frequency' => 1] + self::PROFILING);
        $profile->stop();
        $transport = $this->createMock(ProfileTransportInterface::class);
        $transport->expects(self::never())->method('send');
        $profile->send($span, $transport, Request::create('/'), []);
        $span->end();

        self::assertSame([], self::$requests);
        self::assertNull($this->exporter->getSpans()[0]->getAttributes()->get('pyroscope.profile.id'));
    }

    public function testAnAlreadyEndedSpanNeverTriggersAnUpload(): void
    {
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('finished')->startSpan();
        $profile = new RequestProfile(self::PROFILING);
        $span->end();
        $transport = $this->createMock(ProfileTransportInterface::class);
        $transport->expects(self::never())->method('send');
        $profile->send($span, $transport, Request::create('/'), []);
    }

    public function testLegacyScalarNamesReachTheTransportAsStrings(): void
    {
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('profile')->startSpan();
        try {
            foreach ([[42, '42'], [2.5, '2.5'], [true, '1'], [false, '0']] as [$name, $expected]) {
                $transport = new ProfileCollector(ProfileDelivery::Accepted);
                $profile = new RequestProfile(['application' => $name] + self::PROFILING);
                $deadline = hrtime(true) + 20_000_000;
                while (hrtime(true) < $deadline) {
                    usleep(2000);
                }
                $profile->send($span, $transport, Request::create('/'), []);
                self::assertSame($expected, $transport->profile?->application);
            }
        } finally {
            $span->end();
        }
    }

    public function testRepeatedReadsOfNativeSamplesKeepMemoryBounded(): void
    {
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('memory')->startSpan();
        $request = Request::create('/');
        $transport = new ProfileCollector(ProfileDelivery::Accepted);
        $profile = new RequestProfile(['max_samples' => 1000] + self::PROFILING);
        $deadline = hrtime(true) + 20_000_000;
        while (hrtime(true) < $deadline) {
            usleep(2000);
        }
        try {
            // Reuse one native log to isolate formatting from timer noise and network calls.
            for ($i = 0; $i < 50; ++$i) {
                $profile->send($span, $transport, $request, []);
            }
            self::assertNotNull($transport->profile);
            gc_collect_cycles();
            $before = memory_get_usage();
            for ($i = 0; $i < 3000; ++$i) {
                $profile->send($span, $transport, $request, []);
            }
            gc_collect_cycles();
            self::assertLessThan(96 * 1024, memory_get_usage() - $before);
        } finally {
            $span->end();
        }
    }

    /** @return iterable<string, array{int|string|null, string|null}> */
    public static function responses(): iterable
    {
        yield 'accepted' => [202, null];
        yield 'rejected' => [503, 'profile.upload.failure'];
        yield 'transport exception' => ['exception', 'profile.failure'];
        yield 'failed initialization' => [null, 'profile.upload.failure'];
    }

    #[DataProvider('responses')]
    public function testOnlySuccessfulUploadsLinkTheRequestToItsProfile(int|string|null $status, ?string $failure): void
    {
        self::$response = \is_string($status) ? new \RuntimeException('transport failed') : $status;
        $subscriber = new DiagnosticsSubscriber(sys_get_temp_dir(), ['enabled' => false], self::PROFILING);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($subscriber);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = MainSpan::contextFor($span)->activate();
        try {
            $dispatcher->dispatch(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST), KernelEvents::REQUEST);
            // Allow multiple timer ticks, even if signals interrupt sleep.
            $period = intdiv(1_000_000, self::PROFILING['frequency']);
            $deadline = hrtime(true) + 10 * $period * 1000;
            while (hrtime(true) < $deadline) {
                usleep($period);
            }
            $end = new TerminateEvent($kernel, $request, new Response());
            $dispatcher->dispatch($end, KernelEvents::TERMINATE);
            $dispatcher->dispatch($end, KernelEvents::TERMINATE);
        } finally {
            $subscriber->reset();
            $scope->detach();
            $span->end();
        }

        $record = $this->exporter->getSpans()[0];
        $id = $span->getContext()->getSpanId();
        self::assertSame(202 === $status ? $id : null, $record->getAttributes()->get('pyroscope.profile.id'));
        $points = $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints ?? [];
        if (null !== $failure) {
            self::assertCount(1, $points);
            self::assertSame($failure, $points[0]->attributes->get('traceway.reason'));
            self::assertSame(1, $points[0]->value);
        } else {
            self::assertSame([], $points);
        }
        self::assertCount(1, self::$requests);
        if (null === $status) {
            return;
        }

        $upload = self::$requests[0];
        self::assertStringStartsWith('https://profiles.invalid/path/ingest?', $upload->url);
        self::assertStringNotContainsString($id, $upload->url);
        parse_str(parse_url($upload->url, \PHP_URL_QUERY), $query);
        self::assertSame('orders api', $query['name']);
        self::assertSame('pprof', $query['format']);
        self::assertSame('excimer', $query['spyName']);
        self::assertSame(75, $upload->options[\CURLOPT_TIMEOUT_MS]);
        self::assertSame(\CURLPROTO_HTTP | \CURLPROTO_HTTPS, $upload->options[\CURLOPT_PROTOCOLS]);
        self::assertSame(['Content-Type: application/octet-stream'], $upload->options[\CURLOPT_HTTPHEADER]);
        $body = $upload->options[\CURLOPT_POSTFIELDS];
        self::assertStringContainsString($id, $body);
        self::assertStringContainsString($span->getContext()->getTraceId(), $body);
    }
}
