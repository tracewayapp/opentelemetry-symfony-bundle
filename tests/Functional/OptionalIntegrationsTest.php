<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Functional;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\RateLimit as RateLimitAttribute;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Notifier\Notification\Notification;
use Symfony\Component\Notifier\NotifierInterface;
use Symfony\Component\Notifier\Recipient\Recipient;
use Symfony\Component\Notifier\Recipient\RecipientInterface;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Reservation;
use Traceway\OpenTelemetryBundle\Command\DebugInstrumentationCommand;
use Traceway\OpenTelemetryBundle\Instrumentation\InternalOperation;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Notifier\TraceableNotifier;
use Traceway\OpenTelemetryBundle\RateLimiter\TraceableLimiter;
use Traceway\OpenTelemetryBundle\RateLimiter\TraceableRateLimiterFactory;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\OptionalIntegrationsBundle;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class OptionalIntegrationsTest extends TestCase
{
    use OTelTestTrait;

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function settings(): iterable
    {
        yield 'off by default' => [[], false];
        yield 'enabled' => [['traces' => ['rate_limiter' => true, 'notifier' => true]], true];
        yield 'tracing off' => [['traces' => ['enabled' => false, 'rate_limiter' => true, 'notifier' => true]], false];
        yield 'bundle off' => [['enabled' => false, 'traces' => ['rate_limiter' => true, 'notifier' => true]], false];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('settings')]
    public function testCompiledServicesAndInstrumentationReport(array $options, bool $enabled): void
    {
        $kernel = new OpenTelemetryTestKernel($options, [new OptionalIntegrationsBundle()], [
            'rate_limiter' => ['orders' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute', 'lock_factory' => null]],
            'notifier' => ['admin_recipients' => [['email' => 'private@example.com']]],
        ]);
        $hasFactoryInterface = interface_exists(RateLimiterFactoryInterface::class);
        try {
            $kernel->boot();
            $container = $kernel->getContainer();
            $notifier = $container->get('test.notifier');
            $factory = $container->get('test.orders');
            self::assertInstanceOf(RateLimiterFactory::class, $container->get('test.native_factory'));
            self::assertCount(1, $container->get('test.native_notifier')->getAdminRecipients());
            self::assertSame($enabled, $notifier instanceof TraceableNotifier);
            self::assertSame($enabled && $hasFactoryInterface, $factory instanceof TraceableRateLimiterFactory);

            $report = new CommandTester($container->get(DebugInstrumentationCommand::class));
            self::assertSame(0, $report->execute(['--format' => 'json']));
            $counts = json_decode($report->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['details'];
            self::assertSame((int) $enabled, $counts['traces.notifier']);
            self::assertSame((int) ($enabled && $hasFactoryInterface), $counts['traces.rate_limiter']);
            self::assertSame((int) ($enabled && !$hasFactoryInterface), $counts['traces.rate_limiter.storage']);

            $limiter = $factory->create('private@example.com');
            $notification = new Notification('private subject', ['browser']);
            $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
            $scope = $parent->activate();
            try {
                self::assertTrue($limiter->consume()->isAccepted());
                self::assertFalse($limiter->consume()->isAccepted());
                $limiter->reset();
                $notifier->send($notification, new Recipient('private@example.com'));
                self::assertSame($parent, Span::getCurrent());
            } finally {
                $scope->detach();
                $parent->end();
            }

            $operations = [];
            foreach ($this->exporter->getSpans() as $span) {
                $name = $span->getName();
                if (!str_starts_with($name, 'rate_limiter.') && 'notifier.send' !== $name) {
                    continue;
                }
                self::assertSame($parent->getContext()->getSpanId(), $span->getParentSpanId());
                self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
                self::assertStringNotContainsString('private', json_encode($span->getAttributes()->toArray(), \JSON_THROW_ON_ERROR));
                $operations[$name][] = $span->getAttributes()->toArray();
            }

            if (!$enabled) {
                self::assertSame([], $operations);
            } else {
                self::assertSame([['traceway.notifier.recipient_count' => 1]], $operations['notifier.send']);
                if ($hasFactoryInterface) {
                    self::assertSame([true, false], array_column($operations['rate_limiter.consume'], 'traceway.rate_limiter.accepted'));
                    self::assertCount(1, $operations['rate_limiter.reset']);
                    self::assertArrayNotHasKey('rate_limiter.storage.fetch', $operations);
                } else {
                    self::assertCount(2, $operations['rate_limiter.storage.fetch']);
                    self::assertCount(1, $operations['rate_limiter.storage.delete']);
                    self::assertArrayHasKey('rate_limiter.storage.save', $operations);
                }
            }
        } finally {
            $kernel->shutdown();
        }
    }

    public function testControllerAttributeReportsRejectionWithoutChangingTheHttpException(): void
    {
        if (!class_exists(RateLimitAttribute::class)) {
            self::markTestSkipped('Symfony does not provide the RateLimit controller attribute.');
        }

        $kernel = new OpenTelemetryTestKernel(['traces' => ['rate_limiter' => true]], [], [
            'rate_limiter' => ['orders' => ['policy' => 'fixed_window', 'limit' => 1, 'interval' => '1 minute', 'lock_factory' => null]],
        ]);
        $kernel->boot();
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            $dispatcher = $kernel->getContainer()->get('event_dispatcher');
            $controller = #[RateLimitAttribute('orders')]
                static function (): void {};
            for ($i = 0; $i < 2; ++$i) {
                $event = new ControllerEvent($kernel, $controller, Request::create('/private-url'), HttpKernelInterface::MAIN_REQUEST);
                $dispatcher->dispatch($event, KernelEvents::CONTROLLER);
                $arguments = new ControllerArgumentsEvent($kernel, $event, [], $event->getRequest(), HttpKernelInterface::MAIN_REQUEST);
                $dispatcher->dispatch($arguments, KernelEvents::CONTROLLER_ARGUMENTS);
            }
            self::fail('Expected a rejection on the second call.');
        } catch (TooManyRequestsHttpException $e) {
            self::assertSame(429, $e->getStatusCode());
        } finally {
            $scope->detach();
            $parent->end();
            $kernel->shutdown();
        }
        $results = [];
        foreach ($this->exporter->getSpans() as $span) {
            if ('rate_limiter.consume' === $span->getName()) {
                $results[] = $span->getAttributes()->get('traceway.rate_limiter.accepted');
                self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
            }
        }
        self::assertSame([true, false], $results);
    }

    public function testNoConfiguredServicesDoesNotRequireEitherIntegration(): void
    {
        $kernel = new OpenTelemetryTestKernel(['traces' => ['notifier' => true, 'rate_limiter' => true]], [], ['notifier' => false, 'rate_limiter' => false]);
        try {
            $kernel->boot();
            $report = new CommandTester($kernel->getContainer()->get(DebugInstrumentationCommand::class));
            $report->execute(['--format' => 'json']);
            $counts = json_decode($report->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['details'];
            self::assertSame(0, $counts['traces.notifier']);
            self::assertSame(0, $counts['traces.rate_limiter']);
        } finally {
            $kernel->shutdown();
        }
    }

    public function testReservationKeepsTheOriginalObjectAndArguments(): void
    {
        $reservation = new Reservation(microtime(true), new RateLimit(1, new \DateTimeImmutable(), true, 3));
        $inner = $this->createMock(LimiterInterface::class);
        $inner->expects(self::once())->method('reserve')->with(2, 1.5)->willReturn($reservation);
        $limiter = new TraceableLimiter($inner, new InternalOperation('test'));
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            self::assertSame($reservation, $limiter->reserve(2, 1.5));
        } finally {
            $scope->detach();
            $parent->end();
        }
        self::assertSame('rate_limiter.reserve', $this->exporter->getSpans()[0]->getName());
        self::assertSame(['traceway.rate_limiter.tokens' => 2], $this->exporter->getSpans()[0]->getAttributes()->toArray());
    }

    public function testReadingMetadataCannotReplaceTheDecisionOrLeakTheScope(): void
    {
        $limit = new class(0, new \DateTimeImmutable(), false, 2) extends RateLimit {
            public function isAccepted(): bool
            {
                throw new \RuntimeException('private metadata');
            }
        };
        $inner = $this->createMock(LimiterInterface::class);
        $inner->expects(self::once())->method('consume')->willReturn($limit);
        $limiter = new TraceableLimiter($inner, new InternalOperation('test'));
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            self::assertSame($limit, $limiter->consume());
            self::assertSame($parent, Span::getCurrent());
        } finally {
            $scope->detach();
            $parent->end();
        }

        self::assertSame(StatusCode::STATUS_UNSET, $this->exporter->getSpans()[0]->getStatus()->getCode());
    }

    public function testWorkerDoesNotRetainNotificationOrRecipientObjects(): void
    {
        $inner = new class implements NotifierInterface {
            public function send(Notification $notification, RecipientInterface ...$recipients): void
            {
            }
        };
        $trace = new InternalOperation('test');
        $notifier = new TraceableNotifier($inner, $trace);
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('job')->startSpan();
        $scope = $parent->activate();
        try {
            $notification = new Notification('private subject');
            $recipient = new Recipient('private@example.com');
            $notificationRef = \WeakReference::create($notification);
            $recipientRef = \WeakReference::create($recipient);
            $notifier->send($notification, $recipient);
            unset($notification, $recipient);
            self::assertNull($notificationRef->get());
            self::assertNull($recipientRef->get());
            $trace->reset();
            self::assertSame($parent, Span::getCurrent());
        } finally {
            $scope->detach();
            $parent->end();
        }
    }

    public function testNotifierPreservesFailureWithoutRecordingAddresses(): void
    {
        $inner = $this->createMock(NotifierInterface::class);
        $notification = new Notification('private subject');
        $recipient = new Recipient('private@example.com');
        $error = new \RuntimeException('Cannot reach private@example.com');
        $inner->expects(self::once())->method('send')->with($notification, $recipient)->willThrowException($error);
        $notifier = new TraceableNotifier($inner, new InternalOperation('test'));
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            $notifier->send($notification, $recipient);
            self::fail('The caller must receive the exception.');
        } catch (\RuntimeException $caught) {
            self::assertSame($error, $caught);
            self::assertSame($parent, Span::getCurrent());
        } finally {
            $scope->detach();
            $parent->end();
        }

        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_ERROR, $span->getStatus()->getCode());
        self::assertSame('', $span->getStatus()->getDescription());
        self::assertSame(\RuntimeException::class, $span->getAttributes()->get('error.type'));
        self::assertCount(0, $span->getEvents());
    }

    public function testAbsentAndUnsampledParentsAndWorkerRootsDoNotCreateSpans(): void
    {
        $notifier = $this->createMock(NotifierInterface::class);
        $notifier->expects(self::exactly(3))->method('send');
        $operation = new TraceableNotifier($notifier, new InternalOperation('test'));
        $operation->send(new Notification());
        $unsampled = Span::wrap(SpanContext::create(str_repeat('1', 32), str_repeat('2', 16), 0));
        $worker = Globals::tracerProvider()->getTracer('test')->spanBuilder('worker')->startSpan();
        foreach ([$unsampled->storeInContext(Context::getCurrent()), LongRunningCommandSpan::storeIn($worker->storeInContext(Context::getCurrent()), $worker)] as $context) {
            $scope = $context->activate();
            try {
                $operation->send(new Notification());
            } finally {
                $scope->detach();
            }
        }
        $worker->end();
        self::assertCount(1, $this->exporter->getSpans());
        self::assertSame('worker', $this->exporter->getSpans()[0]->getName());
    }
}
