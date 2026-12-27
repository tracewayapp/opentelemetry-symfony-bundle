<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Profiling;

use OpenTelemetry\API\Globals;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Traceway\OpenTelemetryBundle\Diagnostics\DiagnosticsSubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Profiling\ProfileDelivery;
use Traceway\OpenTelemetryBundle\Profiling\ProfilingServices;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Tests\Profiling\Fixtures\ProfileCollector;

final class ProfilingServicesTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
        Health::configure('test');
    }

    protected function tearDown(): void
    {
        Health::configure(null);
        $this->tearDownOTel();
    }

    public function testInactiveProfilingLeavesTransportAndLabelsUninitialized(): void
    {
        $container = $this->container(false, ProfileDelivery::Accepted);
        $this->request($container->get('subscriber'), false);
        self::assertFalse($container->initialized('collector'));
        self::assertArrayNotHasKey('traceway.instrumentation.events', $this->collectMetrics());
    }

    public static function results(): iterable
    {
        yield 'acknowledged' => [ProfileDelivery::Accepted, null];
        yield 'fully handed off' => [ProfileDelivery::Pending, null];
        yield 'queue full' => [ProfileDelivery::Full, 'profile.upload.full'];
        yield 'timed out' => [ProfileDelivery::TimedOut, 'profile.upload.timeout'];
        yield 'rejected' => [ProfileDelivery::Failed, 'profile.upload.failure'];
    }

    #[RequiresPhpExtension('excimer')]
    #[DataProvider('results')]
    public function testCustomTransportReceivesSamplesAndOnlySafeLabels(ProfileDelivery $delivery, ?string $failure): void
    {
        $container = $this->container(true, $delivery);
        $this->request($container->get('subscriber'), true);
        $profile = $container->get('collector')->profile;
        self::assertNotNull($profile);
        self::assertSame(['route' => 'shop.index'], $profile->labels);
        self::assertSame('shop', $profile->application);
        self::assertGreaterThan(0, $profile->durationNanoseconds);
        $span = $this->exporter->getSpans()[0];
        self::assertStringContainsString($span->getSpanId(), $profile->body);
        self::assertStringContainsString($span->getTraceId(), $profile->body);
        self::assertSame(null === $failure ? $span->getSpanId() : null, $span->getAttributes()->get('pyroscope.profile.id'));
        $points = $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints ?? [];
        if (null === $failure) {
            self::assertSame([], $points);

            return;
        }
        self::assertCount(1, $points);
        self::assertSame($failure, $points[0]->attributes->get('traceway.reason'));
    }

    private function container(bool $active, ProfileDelivery $delivery): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->register('collector', ProfileCollector::class)->setArguments([$delivery])->setPublic(true)->setAutoconfigured(true);
        $profiling = [
            'enabled' => true, 'active' => $active, 'transport' => 'collector', 'endpoint' => '',
            'application' => 'shop', 'request_rate' => 1.0, 'clock' => 'wall', 'frequency' => 500,
            'max_depth' => 12, 'max_samples' => 5,
        ];
        $definition = $container->register('subscriber', DiagnosticsSubscriber::class)
            ->setArguments([sys_get_temp_dir(), ['enabled' => false], $profiling, []])->setPublic(true);
        ProfilingServices::register($container, $definition, $profiling);
        $container->compile();

        return $container;
    }

    private function request(DiagnosticsSubscriber $subscriber, bool $waitForSamples): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $weak = \WeakReference::create($request);
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = MainSpan::contextFor($span)->activate();
        try {
            $subscriber->start(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
            $request->attributes->set('_route', 'shop.index');
            if ($waitForSamples) {
                $deadline = hrtime(true) + 20_000_000;
                while (hrtime(true) < $deadline) {
                    usleep(2000);
                }
            }
            $subscriber->finish(new TerminateEvent($kernel, $request, new Response()));
        } finally {
            $subscriber->reset();
            $scope->detach();
            $span->end();
        }
        unset($request);
        self::assertNull($weak->get());
    }
}
