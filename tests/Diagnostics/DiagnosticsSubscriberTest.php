<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Diagnostics;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\Capture;
use Traceway\OpenTelemetryBundle\Diagnostics\DiagnosticsSubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class DiagnosticsSubscriberTest extends TestCase
{
    use OTelTestTrait;

    private string $directory;
    private string $token;
    private HttpKernelInterface $kernel;
    private SpanInterface $span;

    protected function setUp(): void
    {
        $this->setUpOTel();
        Health::configure('test');
        $this->directory = sys_get_temp_dir().'/traceway-'.bin2hex(random_bytes(8));
        mkdir($this->directory);
        $this->token = bin2hex(random_bytes(24));
        $this->kernel = $this->createStub(HttpKernelInterface::class);
        $this->span = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
    }

    protected function tearDown(): void
    {
        $this->span->end();
        Health::configure(null);
        $this->tearDownOTel();
        @unlink($this->directory.'/traceway-diagnostics.limit');
        rmdir($this->directory);
    }

    public function testOnlyRecordingMainRequestsCanSpendTheDiagnosticsBudget(): void
    {
        $subscriber = $this->subscriber();
        $request = $this->authorizedRequest();
        $subscriber->start($request);
        $inactive = MainSpan::contextFor(Span::getInvalid())->activate();
        try {
            $subscriber->start($request);
        } finally {
            $inactive->detach();
        }

        $scope = MainSpan::contextFor($this->span)->activate();
        try {
            $subscriber->start(new RequestEvent($this->kernel, $request->getRequest(), HttpKernelInterface::SUB_REQUEST));
            self::assertNull(Capture::current());
            self::assertFileDoesNotExist($this->directory.'/traceway-diagnostics.limit');
        } finally {
            $subscriber->reset();
            $scope->detach();
        }
    }

    public function testFinishingOneRequestPreservesAnotherRequestsCaptureAndAiExclusions(): void
    {
        $subscriber = $this->subscriber();
        $first = $this->authorizedRequest();
        $second = $this->authorizedRequest();
        $otherSpan = Globals::tracerProvider()->getTracer('test')->spanBuilder('other')->startSpan();
        $otherContext = MainSpan::contextFor($otherSpan);
        $scope = MainSpan::contextFor($this->span)->activate();
        try {
            $subscriber->start($first);
            $capture = Capture::current();
            self::assertNotNull($capture);
            self::assertNotNull($capture->ai);
            self::assertSame([], $capture->ai->input('private prompt'));
            $other = $otherContext->activate();
            try {
                self::assertNull(Capture::current());
                $subscriber->start($second);
                $otherCapture = Capture::current();
                self::assertNotNull($otherCapture);
                self::assertNotSame($capture, $otherCapture);
                $end = new TerminateEvent($this->kernel, $first->getRequest(), new Response());
                $subscriber->finish($end);
                $subscriber->finish($end);
                self::assertSame($otherCapture, Capture::current());
                $subscriber->reset();
                self::assertNull(Capture::current());
            } finally {
                $other->detach();
            }
            self::assertNull(Capture::current());
        } finally {
            $subscriber->reset();
            $scope->detach();
            $otherSpan->end();
        }
    }

    public function testMissingOrBusyLimitFileFailsClosedAndAllowsRecovery(): void
    {
        $subscriber = $this->subscriber();
        $request = $this->authorizedRequest();
        $scope = MainSpan::contextFor($this->span)->activate();
        try {
            $this->subscriber(directory: $this->directory.'/missing')->start($request);
            self::assertNull(Capture::current());
            $lock = fopen($this->directory.'/traceway-diagnostics.limit', 'c+');
            self::assertIsResource($lock);
            try {
                self::assertTrue(flock($lock, \LOCK_EX | \LOCK_NB));
                $subscriber->start($request);
                self::assertNull(Capture::current());
            } finally {
                fclose($lock);
            }

            $subscriber->start($request);
            self::assertNotNull(Capture::current());
        } finally {
            $subscriber->reset();
            $scope->detach();
        }
    }

    public function testAHeaderReadFailureDoesNotAbortTheRequestOrRecordTheToken(): void
    {
        $event = $this->authorizedRequest();
        $headers = $this->createStub(HeaderBag::class);
        $headers->method('get')->willThrowException(new \RuntimeException($this->token));
        $event->getRequest()->headers = $headers;
        $scope = MainSpan::contextFor($this->span)->activate();
        try {
            $this->subscriber()->start($event);
            self::assertNull(Capture::current());
            $this->assertFailure('diagnostics.failure');
        } finally {
            $scope->detach();
        }
    }

    public function testInvalidProfileEndpointKeepsAuthorizedDiagnosticsUntilTermination(): void
    {
        $subscriber = $this->subscriber(['enabled' => true, 'request_rate' => 0.0, 'endpoint' => 'https://user:pass@example.invalid']);
        $event = $this->authorizedRequest();
        $scope = MainSpan::contextFor($this->span)->activate();
        try {
            $subscriber->start($event);
            self::assertNotNull(Capture::current());
            $this->assertFailure('profile.configuration');
            $subscriber->finish(new TerminateEvent($this->kernel, $event->getRequest(), new Response()));
            self::assertNull(Capture::current());
        } finally {
            $subscriber->reset();
            $scope->detach();
        }
    }

    public function testZeroRateAndInactiveProfilingAvoidTheUploader(): void
    {
        $scope = MainSpan::contextFor($this->span)->activate();
        try {
            $zeroRate = $this->subscriber(['enabled' => true, 'request_rate' => 0.0, 'endpoint' => 'invalid']);
            $zeroRate->start(new RequestEvent($this->kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST));
            self::assertNull(Capture::current());

            $inactive = $this->subscriber(['enabled' => true, 'active' => false, 'request_rate' => 1.0, 'endpoint' => 'invalid']);
            $event = $this->authorizedRequest();
            $inactive->start($event);
            self::assertNotNull(Capture::current());
            $inactive->reset();
            self::assertArrayNotHasKey('traceway.instrumentation.events', $this->collectMetrics());
        } finally {
            $scope->detach();
        }
    }

    public function testRandomProfilingNeverGrantsDiagnosticsPrivileges(): void
    {
        $subscriber = $this->subscriber([
            'enabled' => true, 'request_rate' => 1.0, 'endpoint' => 'http://127.0.0.1:4040',
            'clock' => 'wall', 'frequency' => 100, 'max_depth' => 12, 'max_samples' => 50,
            'timeout_ms' => 100, 'application' => 'test',
        ]);
        $event = new RequestEvent($this->kernel, Request::create('/'), HttpKernelInterface::MAIN_REQUEST);
        $scope = MainSpan::contextFor($this->span)->activate();
        try {
            $subscriber->start($event);
            self::assertNull(Capture::current());
            self::assertFileDoesNotExist($this->directory.'/traceway-diagnostics.limit');
            if (\extension_loaded('excimer') && \extension_loaded('curl')) {
                self::assertArrayNotHasKey('traceway.instrumentation.events', $this->collectMetrics());
            } else {
                $this->assertFailure('profile.unavailable');
            }
        } finally {
            $subscriber->reset();
            $scope->detach();
        }
    }

    private function authorizedRequest(): RequestEvent
    {
        $request = Request::create('/');
        $request->headers->set('X-Traceway-Diagnostics', $this->token);

        return new RequestEvent($this->kernel, $request, HttpKernelInterface::MAIN_REQUEST);
    }

    /** @param array<string, mixed> $profile */
    private function subscriber(array $profile = ['enabled' => false], ?string $directory = null): DiagnosticsSubscriber
    {
        return new DiagnosticsSubscriber($directory ?? $this->directory, [
            'enabled' => true, 'token' => $this->token, 'max_per_minute' => 10, 'max_statements' => 1,
            'capture_cache' => true, 'capture_kernel_events' => true, 'capture_ai_content' => true,
        ], $profile, ['input_messages']);
    }

    private function assertFailure(string $reason): void
    {
        $points = $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints;
        self::assertCount(1, $points);
        self::assertSame(['traceway.reason' => $reason], $points[0]->attributes->toArray());
        self::assertSame(1, $points[0]->value);
    }
}
