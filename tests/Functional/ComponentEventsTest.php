<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Functional;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextKeys;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;
use Symfony\Component\Security\Http\Event\SwitchUserEvent;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\Event\CompletedEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\MarkingStore\MethodMarkingStore;
use Symfony\Component\Workflow\Transition;
use Symfony\Component\Workflow\Workflow;
use Symfony\Component\Workflow\WorkflowInterface;
use Traceway\OpenTelemetryBundle\Command\DebugInstrumentationCommand;
use Traceway\OpenTelemetryBundle\EventSubscriber\ApiPlatformSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\SecuritySubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\WorkflowSubscriber;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\IntegrationEvent;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Redis\RedisTelemetry;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\RedisTestBundle;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class ComponentEventsTest extends TestCase
{
    use OTelTestTrait;

    private const ENABLED = ['api_platform' => true, 'workflow' => true, 'security' => true, 'redis' => true];

    protected function setUp(): void
    {
        $this->setUpOTel();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testRegistrationsAreOptInAndRespectTheMasterSwitches(): void
    {
        foreach ([[], ['traces' => self::ENABLED], ['enabled' => false, 'traces' => self::ENABLED], ['traces' => ['enabled' => false] + self::ENABLED]] as $options) {
            $kernel = new OpenTelemetryTestKernel($options, [new RedisTestBundle()]);
            try {
                $kernel->boot();
                $command = new CommandTester($kernel->getContainer()->get(DebugInstrumentationCommand::class));
                $command->execute(['--format' => 'json']);
                $counts = json_decode($command->getDisplay(), true, flags: \JSON_THROW_ON_ERROR)['details'];
                $enabled = ['traces' => self::ENABLED] === $options;
                foreach (['api_platform', 'workflow', 'security'] as $integration) {
                    self::assertSame((int) $enabled, $counts['traces.'.$integration]);
                }
                self::assertSame($enabled ? 2 : 0, $counts['traces.redis.predis']);
            } finally {
                $kernel->shutdown();
            }
        }
    }

    public function testOnlyBoundFibersCanEmitEventsOrRedisSpansOnTheParent(): void
    {
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        $trace = new RedisTelemetry('test');
        try {
            (new \Fiber(static function () use ($trace): void {
                self::assertNull(IntegrationEvent::target());
                self::assertNull($trace->start('GET'));
            }))->start();
            (new \Fiber(FiberContext::wrap(static function () use ($trace, $parent): void {
                self::assertSame($parent, IntegrationEvent::target());
                $open = $trace->start('GET');
                self::assertNotNull($open);
                RedisTelemetry::finish($open, null);
            })))->start();
        } finally {
            $scope->detach();
            $parent->end();
        }

        self::assertCount(2, $this->exporter->getSpans());
        self::assertSame($parent->getContext()->getSpanId(), $this->exporter->getSpans()[0]->getParentSpanId());
    }

    public function testApiPlatformMetadataStaysOnTheMainRequestWithoutUriValues(): void
    {
        $kernel = new OpenTelemetryTestKernel(['traces' => ['api_platform' => true]]);
        $kernel->boot();
        $dispatcher = $kernel->getContainer()->get('event_dispatcher');
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = MainSpan::contextFor($parent)->activate();
        try {
            $request = Request::create('/private/customer@example.com');
            $request->attributes->set('_api_operation', (new GetCollection())->withName('list_orders')->withShortName('Order'));
            $dispatcher->dispatch(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()), KernelEvents::RESPONSE);
            $request->attributes->set('_api_operation', (new Get())->withName('other_operation')->withShortName('Private'));
            $dispatcher->dispatch(new ResponseEvent($kernel, $request, HttpKernelInterface::SUB_REQUEST, new Response()), KernelEvents::RESPONSE);
            (new \Fiber(static function () use ($kernel, $request, $dispatcher): void {
                $dispatcher->dispatch(new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()), KernelEvents::RESPONSE);
            }))->start();
        } finally {
            $scope->detach();
            $parent->end();
            $kernel->shutdown();
        }

        self::assertSame([
            'traceway.api_platform.operation' => 'list_orders',
            'traceway.api_platform.collection' => true,
            'traceway.api_platform.resource' => 'Order',
        ], $this->exporter->getSpans()[0]->getAttributes()->toArray());
    }

    public function testGeneratedOperationNamesContainingPathsAreOmitted(): void
    {
        $kernel = new OpenTelemetryTestKernel(['traces' => ['api_platform' => true]]);
        $kernel->boot();
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = MainSpan::contextFor($parent)->activate();
        try {
            $request = Request::create('/private/customer@example.com');
            $request->attributes->set('_api_operation', (new Get())->withName('_api_/private/{id}_get')->withShortName('customer@example.com'));
            $kernel->getContainer()->get('event_dispatcher')->dispatch(
                new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, new Response()),
                KernelEvents::RESPONSE
            );
        } finally {
            $scope->detach();
            $parent->end();
            $kernel->shutdown();
        }

        self::assertSame([
            'traceway.api_platform.operation' => 'Get',
            'traceway.api_platform.collection' => false,
        ], $this->exporter->getSpans()[0]->getAttributes()->toArray());
    }

    public function testApiPlatformFallsBackToTheShortResourceClassOnlyOnTheMainSpan(): void
    {
        $request = Request::create('/orders/42');
        $request->attributes->set('_api_operation', (new Get())->withClass('Acme\\PrivateNamespace\\Order'));
        $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, new Response());
        $subscriber = new ApiPlatformSubscriber();
        $span = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = MainSpan::contextFor($span)->activate();
        try {
            $subscriber->onResponse($event);
        } finally {
            $scope->detach();
            $span->end();
        }

        $subscriber->onResponse($event);
        self::assertCount(1, $this->exporter->getSpans());
        self::assertSame('Order', $this->exporter->getSpans()[0]->getAttributes()->get('traceway.api_platform.resource'));
    }

    public function testWorkerRootDoesNotAccumulateEventsBetweenMessages(): void
    {
        $worker = Globals::tracerProvider()->getTracer('test')->spanBuilder('messenger:consume')->startSpan();
        $scope = LongRunningCommandSpan::storeIn($worker->storeInContext(Context::getCurrent()), $worker)->activate();
        try {
            (new WorkflowSubscriber())->onCompleted(new CompletedEvent(new \stdClass(), new Marking()));
            (new SecuritySubscriber())->onEvent(new LogoutEvent(Request::create('/logout'), null));
        } finally {
            $scope->detach();
            $worker->end();
        }

        self::assertCount(0, $this->exporter->getSpans()[0]->getEvents());
    }

    public function testRecordingFailuresDoNotInterruptApplicationEvents(): void
    {
        $span = $this->createMock(SpanInterface::class);
        $span->method('isRecording')->willReturn(true);
        $span->expects(self::once())->method('setAttributes')->willThrowException(new \RuntimeException('metadata'));
        $span->expects(self::exactly(2))->method('addEvent')->willThrowException(new \RuntimeException('event'));
        $scope = MainSpan::storeIn(Context::getCurrent()->with(ContextKeys::span(), $span), $span)->activate();
        try {
            $request = Request::create('/orders');
            $request->attributes->set('_api_operation', new GetCollection());
            $response = new Response();
            $event = new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST, $response);
            (new ApiPlatformSubscriber())->onResponse($event);
            self::assertSame($response, $event->getResponse());

            $workflow = $this->createStub(WorkflowInterface::class);
            $workflow->method('getName')->willReturn('invoice');
            (new WorkflowSubscriber())->onCompleted(new CompletedEvent(new \stdClass(), new Marking(), null, $workflow));
            $logout = new LogoutEvent($request, null);
            (new SecuritySubscriber())->onEvent($logout);
            self::assertNull($logout->getResponse());
        } finally {
            $scope->detach();
        }
    }

    public function testWorkflowAndSecurityEventsDoNotRecordSubjectsTokensOrExceptions(): void
    {
        $kernel = new OpenTelemetryTestKernel(['traces' => ['workflow' => true, 'security' => true]]);
        $kernel->boot();
        $dispatcher = $kernel->getContainer()->get('event_dispatcher');
        $workflow = new Workflow(
            new Definition(['draft', 'approved'], [new Transition('approve', 'draft', 'approved')]),
            new MethodMarkingStore(true, 'state'),
            $dispatcher,
            'invoice'
        );
        $subject = new class {
            public string $state = 'draft';
            public string $private = 'customer@example.com';

            public function getState(): string
            {
                return $this->state;
            }

            public function setState(string $state): void
            {
                $this->state = $state;
            }
        };
        $weak = \WeakReference::create($subject);
        $authenticator = $this->createStub(AuthenticatorInterface::class);
        $token = $this->createStub(TokenInterface::class);
        $request = Request::create('/private');
        $passport = new SelfValidatingPassport(new UserBadge('customer@example.com'));
        $parent = Globals::tracerProvider()->getTracer('test')->spanBuilder('request')->startSpan();
        $scope = $parent->activate();
        try {
            $workflow->apply($subject, 'approve', ['secret' => 'private']);
            self::assertSame('approved', $subject->state);
            unset($subject);
            self::assertNull($weak->get());
            $failure = new LoginFailureEvent(new BadCredentialsException('private'), $authenticator, $request, null, 'private');
            $dispatcher->dispatch($failure);
            self::assertNull($failure->getResponse());
            $dispatcher->dispatch(new LoginSuccessEvent($authenticator, $passport, $token, $request, null, 'private'));
            $dispatcher->dispatch(new SwitchUserEvent($request, $this->createStub(UserInterface::class), $token));
            $dispatcher->dispatch(new LogoutEvent($request, $token));
        } finally {
            $scope->detach();
            $parent->end();
            $kernel->shutdown();
        }

        $span = $this->exporter->getSpans()[0];
        self::assertSame(StatusCode::STATUS_UNSET, $span->getStatus()->getCode());
        $events = [];
        foreach ($span->getEvents() as $event) {
            $events[] = [$event->getName(), $event->getAttributes()->toArray()];
        }
        self::assertSame([
            ['traceway.workflow.completed', ['traceway.workflow.name' => 'invoice', 'traceway.workflow.transition' => 'approve']],
            ['traceway.security.login.failure', []],
            ['traceway.security.login.success', []],
            ['traceway.security.switch_user', []],
            ['traceway.security.logout', []],
        ], $events);
    }
}
