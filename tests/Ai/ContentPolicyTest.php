<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Ai;

use OpenTelemetry\Context\Context;
use PHPUnit\Framework\Attributes\DataProvider;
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
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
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

    public function testOnlySelectedOperationsCanCaptureContentAndExclusionsAlwaysWin(): void
    {
        $stack = new RequestStack();
        $policy = new ContentPolicy($stack, ['shop_private*'], ['app:private'], ['shop_*_public'], ['app:*'], true);
        self::assertTrue($policy->denied());
        $output = new NullOutput();
        $input = new ArrayInput([]);
        $command = new Command('app:answer');
        $policy->onCommand(new ConsoleCommandEvent($command, $input, $output));
        self::assertFalse($policy->denied());
        $stack->push($request = new Request(attributes: ['_route' => 'shop_support_public']));
        self::assertFalse($policy->denied());
        $request->attributes->set('_route', 'shop_private_public');
        self::assertTrue($policy->denied());
        $stack->push(new Request(attributes: ['_route' => 'shop_help_public']));
        self::assertTrue($policy->denied(), 'An excluded parent remains private.');
        $stack->pop();
        $request->attributes->set('_route', 'shop_admin');
        self::assertTrue($policy->denied(), 'An unmatched route cannot inherit permission from the command.');
        $stack->pop();

        $observed = [];
        $bus = new MessageBus([
            new ContentMiddleware([\DateTimeImmutable::class], [\DateTimeInterface::class, 'std*']),
            new HandleMessageMiddleware(new HandlersLocator(['*' => [static function () use ($policy, &$observed): void {
                $observed[] = $policy->denied();
            }]])),
        ]);
        $bus->dispatch(new \DateTime());
        $bus->dispatch(new \DateTimeImmutable());
        $bus->dispatch(new \ArrayObject());
        $bus->dispatch(new \stdClass());
        self::assertSame([false, true, true, false], $observed);
        self::assertFalse($policy->denied());
        $policy->onTerminate(new ConsoleTerminateEvent($command, $input, $output, 0));
        self::assertTrue($policy->denied());

        $policy->onCommand(new ConsoleCommandEvent(new Command('app:private'), $input, $output));
        $bus->dispatch(new \DateTime());
        self::assertTrue($observed[4], 'An excluded command also blocks eligible messages.');
        unset($input);
        gc_collect_cycles();
        self::assertTrue($policy->denied());
    }

    public function testSelectedCommandsDoNotEnableAllWorkerMessages(): void
    {
        $container = new ContainerBuilder();
        (new OpenTelemetryExtension())->load([['traces' => ['ai' => [
            'record_content' => true,
            'included_commands' => ['app:*'],
        ]]]], $container);
        self::assertTrue($container->getDefinition('open_telemetry.ai.content_policy')->hasTag('kernel.event_subscriber'));
        self::assertSame([[], [], true], $container->getDefinition('open_telemetry.ai.content_middleware')->getArguments());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPatterns(): iterable
    {
        foreach (['two words', 'admin**', '[ab]', 'message?', str_repeat('x', 256)] as $pattern) {
            yield $pattern => [$pattern];
        }
    }

    #[DataProvider('invalidPatterns')]
    public function testInvalidPatternsFailAtCompileTime(string $pattern): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new OpenTelemetryExtension())->load([['traces' => ['ai' => ['included_routes' => [$pattern]]]]], new ContainerBuilder());
    }
}
