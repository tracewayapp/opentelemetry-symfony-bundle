<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Ai;

use OpenTelemetry\Context\Context;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Traceway\OpenTelemetryBundle\Ai\ContentMiddleware;
use Traceway\OpenTelemetryBundle\Ai\ContentPolicy;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\MessengerMiddlewarePass;
use Traceway\OpenTelemetryBundle\DependencyInjection\OpenTelemetryExtension;

final class ContentPolicyTest extends TestCase
{
    public function testExcludedCommandAndUnresolvedOrExcludedRoute(): void
    {
        $requests = new RequestStack();
        $policy = new ContentPolicy($requests, ['payment'], ['app:private']);
        self::assertFalse($policy->denied());
        $command = new Command('app:private');
        $input = new ArrayInput([]);
        $output = new NullOutput();
        $policy->onCommand(new ConsoleCommandEvent($command, $input, $output));
        self::assertTrue($policy->denied());
        $policy->onTerminate(new ConsoleTerminateEvent($command, $input, $output, 0));
        self::assertFalse($policy->denied());
        $requests->push($request = new Request());
        self::assertTrue($policy->denied());
        $request->attributes->set('_route', 'payment');
        $requests->push(new Request(attributes: ['_route' => 'fragment']));
        self::assertTrue($policy->denied());
        $request->attributes->set('_route', 'public');
        self::assertFalse($policy->denied());
    }

    public function testMessageExclusionIsUnwoundAfterFailure(): void
    {
        if (!class_exists(MessageBus::class)) {
            self::markTestSkipped('Messenger unavailable.');
        }
        $policy = new ContentPolicy(null, [], []);
        $previous = Context::getCurrent();
        $handler = new class($policy) implements MiddlewareInterface {
            public function __construct(private readonly ContentPolicy $policy)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                throw new \RuntimeException($this->policy->denied() ? 'private' : 'public');
            }
        };
        $bus = new MessageBus([new ContentMiddleware([\DateTimeInterface::class]), $handler]);
        foreach (['private' => new \DateTimeImmutable(), 'public' => new \stdClass()] as $expected => $message) {
            try {
                $bus->dispatch($message);
                self::fail('The handler should have thrown.');
            } catch (\RuntimeException $error) {
                self::assertSame($expected, $error->getMessage());
            }
            self::assertFalse($policy->denied());
            self::assertSame($previous, Context::getCurrent());
        }
    }

    public function testDiagnosticsEnforcesExclusionsOnAllBusesEvenWithoutMessengerTracing(): void
    {
        if (!class_exists(MessageBus::class)) {
            self::markTestSkipped('Messenger unavailable.');
        }
        $container = new ContainerBuilder();
        $container->register('secondary')->addTag('messenger.bus');
        $container->setParameter('secondary.middleware', [['id' => 'handle_message']]);
        (new OpenTelemetryExtension())->load([[
            'privacy' => ['redacted_fields' => ['account']],
            'diagnostics' => ['enabled' => true, 'capture_ai_content' => true, 'token' => str_repeat('x', 32)],
            'traces' => ['messenger' => false, 'ai' => [
                'excluded_commands' => ['app:private'],
                'excluded_messages' => [\DateTimeInterface::class],
                'excluded_content' => ['reasoning'],
            ]],
        ]], $container);
        (new MessengerMiddlewarePass())->process($container);
        self::assertSame(['account'], $container->getParameter('open_telemetry.privacy.redacted_fields'));
        self::assertSame(['reasoning'], $container->getDefinition('open_telemetry.diagnostics')->getArgument(3));
        self::assertTrue($container->getDefinition('open_telemetry.ai.content_policy')->hasTag('kernel.event_subscriber'));
        self::assertSame('open_telemetry.ai.content_middleware', $container->getParameter('secondary.middleware')[0]['id']);
    }

    public function testUnknownExclusionFailsAtCompileTime(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new OpenTelemetryExtension())->load([['traces' => ['ai' => ['excluded_content' => ['typo']]]]], new ContainerBuilder());
    }
}
