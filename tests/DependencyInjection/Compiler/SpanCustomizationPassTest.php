<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\DependencyInjection\Compiler;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\SpanCustomizationPass;
use Traceway\OpenTelemetryBundle\EventSubscriber\ConsoleSubscriber;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanCustomization;
use Traceway\OpenTelemetryBundle\Messenger\OpenTelemetryMiddleware;

final class SpanCustomizationPassTest extends TestCase
{
    public function testApplicationOverridesKeepTheirCustomizationReferences(): void
    {
        $container = new ContainerBuilder();
        $pass = new SpanCustomizationPass();
        $id = 'open_telemetry.customization';
        $reference = new Reference($id);
        $subscriber = $container->register('open_telemetry.http_server.subscriber', OpenTelemetrySubscriber::class)
            ->setArgument('$customization', $reference);

        $pass->process($container);
        self::assertSame($reference, $subscriber->getArgument('$customization'));

        $customization = $container->register($id, SpanCustomization::class);
        $pass->process($container);
        self::assertSame($reference, $subscriber->getArgument('$customization'));

        $customization->setArguments([new TaggedIteratorArgument('traceway.span_attributes'), new TaggedIteratorArgument('traceway.span_name')]);
        $customization->setFactory('app_customization_factory');
        $pass->process($container);
        self::assertSame($reference, $subscriber->getArgument('$customization'));

        $customization->setFactory(null);
        $subscriber->setFactory('app_subscriber_factory');
        $pass->process($container);
        self::assertSame($reference, $subscriber->getArgument('$customization'));
    }

    public static function tags(): iterable
    {
        yield 'empty' => [null];
        yield 'attributes only' => ['traceway.span_attributes'];
        yield 'names only' => ['traceway.span_name'];
    }

    #[DataProvider('tags')]
    public function testOnlyUnusedCustomizationIsRemoved(?string $tag): void
    {
        $container = new ContainerBuilder();
        $container->addCompilerPass(new SpanCustomizationPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->register('open_telemetry.customization', SpanCustomization::class)
            ->setArguments([new TaggedIteratorArgument('traceway.span_attributes'), new TaggedIteratorArgument('traceway.span_name')]);
        if (null !== $tag) {
            $container->register('custom', \stdClass::class)->addTag($tag);
        }
        $consumers = [
            'http_server.subscriber' => OpenTelemetrySubscriber::class,
            'console.subscriber' => ConsoleSubscriber::class,
            'messenger.middleware' => OpenTelemetryMiddleware::class,
        ];
        foreach ($consumers as $name => $class) {
            $container->register('open_telemetry.'.$name, $class)
                ->setArgument('$customization', new Reference('open_telemetry.customization'))
                ->setPublic(true);
        }
        $container->compile();

        foreach ($consumers as $name => $class) {
            $consumer = $container->get('open_telemetry.'.$name);
            self::assertInstanceOf($class, $consumer);
            $customization = (new \ReflectionProperty($class, 'customization'))->getValue($consumer);
            self::assertSame(null !== $tag, null !== $customization);
        }
    }
}
