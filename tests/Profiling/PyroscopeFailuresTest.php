<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Profiling;

use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\DiagnosticsSubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Profiling\Profile;
use Traceway\OpenTelemetryBundle\Profiling\ProfileDelivery;
use Traceway\OpenTelemetryBundle\Profiling\PyroscopeTransport;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

#[RequiresPhpExtension('curl')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PyroscopeFailuresTest extends TestCase
{
    use OTelTestTrait;

    public static string $mode;
    public static int $ticks = 0;
    public static ?\CurlHandle $refused = null;

    protected function setUp(): void
    {
        require __DIR__.'/Fixtures/multi.php';
        $this->setUpOTel();
        Health::configure('test');
    }

    protected function tearDown(): void
    {
        Health::configure(null);
        $this->tearDownOTel();
    }

    public static function failures(): iterable
    {
        yield ['no async DNS', ProfileDelivery::Failed];
        yield ['refused', ProfileDelivery::Failed];
        yield ['attach failure', ProfileDelivery::Failed];
        yield ['multi failure', ProfileDelivery::Failed];
        yield ['invalid completion', ProfileDelivery::Failed];
        yield ['select failure', ProfileDelivery::Failed];
        yield ['expired', ProfileDelivery::TimedOut];
    }

    #[DataProvider('failures')]
    public function testFailedUploadReleasesItsSlot(string $mode, ProfileDelivery $result): void
    {
        self::$mode = $mode;
        $transport = new PyroscopeTransport('http://example.invalid', 100, true, 1, 10);
        self::assertSame($result, $transport->send(new Profile('body', 'shop', [], 1, 1)));
        self::assertFalse($transport->full());
    }

    public function testTimerProgressAndRecoveryAfterReapingFails(): void
    {
        self::$mode = 'timer';
        $transport = new PyroscopeTransport('http://example.invalid', 100, true, 1, 100);
        $profile = new Profile('body', 'shop', [], 1, 1);
        self::assertSame(ProfileDelivery::Pending, $transport->send($profile));
        self::assertSame(3, self::$ticks);

        self::$mode = 'multi failure';
        $transport->reap();
        self::assertFalse($transport->full());
        $this->assertHealth('profile.upload.failure');

        self::$mode = 'sent';
        self::assertSame(ProfileDelivery::Pending, $transport->send($profile));
    }

    public static function unavailable(): iterable
    {
        yield ['no async DNS', 'profile.unavailable'];
        yield ['sent', 'profile.upload.full'];
    }

    #[RequiresPhpExtension('excimer')]
    #[DataProvider('unavailable')]
    public function testSkipSamplingWhenTheUploaderCannotAcceptAnotherRequest(string $mode, string $reason): void
    {
        self::$mode = $mode;
        $transport = new PyroscopeTransport('http://example.invalid', 100, true, 1, 100);
        if ('sent' === $mode) {
            self::assertSame(ProfileDelivery::Pending, $transport->send(new Profile('body', 'shop', [], 1, 1)));
        }
        $subscriber = new DiagnosticsSubscriber(sys_get_temp_dir(), ['enabled' => false], [
            'enabled' => true, 'request_rate' => 1.0, 'clock' => 'wall',
        ], [], static fn () => $transport);
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = MainSpan::contextFor($span)->activate();
        try {
            $kernel = $this->createStub(HttpKernelInterface::class);
            $subscriber->start(new RequestEvent($kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST));
            $this->assertHealth($reason);
        } finally {
            $subscriber->reset();
            $scope->detach();
            $span->end();
        }
    }

    private function assertHealth(string $reason): void
    {
        $points = $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints;
        self::assertCount(1, $points);
        self::assertSame($reason, $points[0]->attributes->get('traceway.reason'));
    }
}
