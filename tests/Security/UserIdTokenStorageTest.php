<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Security;

use OpenTelemetry\API\Globals;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\UserIdPass;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Security\UserIdTokenStorage;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;

final class UserIdTokenStorageTest extends TestCase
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

    public function testTheRequestSpanGetsTheUserWhateverSpanIsActive(): void
    {
        $subscriber = new OpenTelemetrySubscriber();
        $kernel = $this->createStub(HttpKernelInterface::class);
        $request = Request::create('/');
        $subscriber->onRequest(new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST));
        $step = OpenSpan::activate($this, Globals::tracerProvider()->getTracer('test')->spanBuilder('kernel.request')->startSpan());

        (new UserIdTokenStorage())->setToken(new UsernamePasswordToken(new InMemoryUser('bob', null), 'main'));

        $step->end();
        $subscriber->onTerminate(new TerminateEvent($kernel, $request, new Response()));
        [$inner, $server] = $this->exporter->getSpans();
        self::assertNull($inner->getAttributes()->get('user.id'));
        self::assertSame('bob', $server->getAttributes()->get('user.id'));
    }

    public function testALazyFirewallIsNotForcedToAuthenticate(): void
    {
        $storage = new UserIdTokenStorage();
        $storage->setInitializer(static fn () => self::fail('reading the token would start the session'));

        $storage->setToken(null);
        $storage->reset();

        self::assertSame([], $this->exporter->getSpans());
    }

    public function testThePassSwapsOnlySymfonysOwnStorage(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.traces.record_user_id', true);
        $container->register('security.untracked_token_storage', TokenStorage::class);
        (new UserIdPass())->process($container);
        self::assertSame(UserIdTokenStorage::class, $container->getDefinition('security.untracked_token_storage')->getClass());

        $container->register('security.untracked_token_storage', \stdClass::class);
        (new UserIdPass())->process($container);
        self::assertSame(\stdClass::class, $container->getDefinition('security.untracked_token_storage')->getClass());
    }

    public function testTheOptionNeedsSecurityBundle(): void
    {
        $container = new ContainerBuilder();
        (new UserIdPass())->process($container);

        $container->setParameter('open_telemetry.traces.record_user_id', true);
        $this->expectException(\LogicException::class);
        (new UserIdPass())->process($container);
    }
}
