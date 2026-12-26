<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\DependencyInjection\Compiler;

use GuzzleHttp\Client as GuzzleClient;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\Psr18Client;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\Psr18ClientTracingPass;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\InstrumentedPsr18Client;
use Traceway\OpenTelemetryBundle\HttpClient\Psr\RequestMeter;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\PlainPsr18Client;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\Psr18ClassConsumer;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\Psr18InterfaceConsumer;
use Traceway\OpenTelemetryBundle\Tests\Fixtures\Psr18SetterConsumer;

final class Psr18ClientTracingPassTest extends TestCase
{
    public function testDecoratesPsr18ClientServices(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.other', new Definition(\stdClass::class));

        (new Psr18ClientTracingPass())->process($container);

        self::assertTrue($container->hasDefinition('app.psr18.otel'));
        $decorator = $container->getDefinition('app.psr18.otel');
        self::assertSame(InstrumentedPsr18Client::class, $decorator->getClass());
        self::assertSame(['app.psr18', 'app.psr18.otel.inner', -16], $decorator->getDecoratedService());
        self::assertSame('test-tracer', $decorator->getArgument('$tracerName'));
        self::assertSame(['collector.internal'], $decorator->getArgument('$excludedHosts'));
        self::assertTrue($decorator->hasTag('kernel.reset'));
        self::assertNull($decorator->getArgument('$meter'));
        self::assertFalse($container->hasDefinition('app.other.otel'));
    }

    public function testSkipsClientsWithInterfacesTheDecoratorWouldHide(): void
    {
        $container = $this->container(true);
        $container->setDefinition('psr18.http_client', new Definition(Psr18Client::class));
        $container->setDefinition('app.guzzle', new Definition(GuzzleClient::class));

        (new Psr18ClientTracingPass())->process($container);

        self::assertFalse($container->hasDefinition('psr18.http_client.otel'), 'Psr18Client is also a PSR-17 factory');
        self::assertFalse($container->hasDefinition('app.guzzle.otel'), 'Guzzle is GuzzleHttp\\ClientInterface');
    }

    public function testDecoratesDefinitionsDeclaredAsTheInterface(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.discovered', (new Definition(ClientInterface::class))->setFactory(['Http\\Discovery\\Psr18ClientDiscovery', 'find']));

        (new Psr18ClientTracingPass())->process($container);

        self::assertTrue($container->hasDefinition('app.discovered.otel'));
    }

    public function testSkipsAbstractAndSyntheticDefinitions(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.abstract', (new Definition(PlainPsr18Client::class))->setAbstract(true));
        $container->setDefinition('app.synthetic', (new Definition(PlainPsr18Client::class))->setSynthetic(true));

        (new Psr18ClientTracingPass())->process($container);

        self::assertFalse($container->hasDefinition('app.abstract.otel'));
        self::assertFalse($container->hasDefinition('app.synthetic.otel'));
    }

    public function testToleratesServiceClassesThatCannotBeAutoloaded(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.broken', new Definition('App\\Missing\\ClassWithUninstalledParent'));
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));

        (new Psr18ClientTracingPass())->process($container);

        self::assertFalse($container->hasDefinition('app.broken.otel'));
        self::assertTrue($container->hasDefinition('app.psr18.otel'));
    }

    public function testMeterIsWiredWhenHttpClientMetricsAreOn(): void
    {
        $container = $this->container(true);
        $container->setParameter('open_telemetry.http_client_metrics_enabled', true);
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));

        (new Psr18ClientTracingPass())->process($container);

        self::assertEquals(new Reference(Psr18ClientTracingPass::REQUEST_METER_ID), $container->getDefinition('app.psr18.otel')->getArgument('$meter'));
        self::assertTrue($container->has(RequestMeter::class));
    }

    public function testExcludedServiceIsLeftUndecorated(): void
    {
        $container = $this->container(true);
        $container->setParameter('open_telemetry.http_client.excluded_services', ['app.sdk']);
        $container->setDefinition('app.sdk', new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));

        (new Psr18ClientTracingPass())->process($container);

        self::assertFalse($container->hasDefinition('app.sdk.otel'));
        self::assertTrue($container->hasDefinition('app.psr18.otel'));
        self::assertSame(['app.psr18'], $container->getParameter('open_telemetry.http_client.instrumented.psr18'));
    }

    public function testLeavesAloneAClientAServiceAsksForByItsClass(): void
    {
        $container = $this->container(true);
        $container->setDefinition(PlainPsr18Client::class, new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.consumer', (new Definition(Psr18ClassConsumer::class))->setAutowired(true));

        (new Psr18ClientTracingPass())->process($container);

        self::assertFalse($container->hasDefinition(PlainPsr18Client::class.'.otel'), 'The consumer would get a decorator that is no PlainPsr18Client, and fail with a TypeError.');
        self::assertSame([], $container->getParameter('open_telemetry.http_client.instrumented.psr18'));
        self::assertSame([PlainPsr18Client::class => 'app.consumer'], $container->getParameter('open_telemetry.http_client.skipped.psr18'));
    }

    public function testLeavesAloneAClientAMethodCallAsksForByItsClass(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.consumer', (new Definition(Psr18SetterConsumer::class))->addMethodCall('setClient', [new Reference('app.psr18')]));

        (new Psr18ClientTracingPass())->process($container);

        self::assertFalse($container->hasDefinition('app.psr18.otel'));
    }

    public function testMethodsTheContainerDoesNotCallAndUnionTypesDoNotCount(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.consumer', (new Definition(Psr18SetterConsumer::class))->addMethodCall('setAnyClient', [new Reference('app.psr18')]));

        (new Psr18ClientTracingPass())->process($container);

        self::assertTrue($container->hasDefinition('app.psr18.otel'));
    }

    public function testAChildDefinitionCountsWithTheClassOfItsParent(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.abstract_consumer', (new Definition(Psr18ClassConsumer::class))->setAbstract(true));
        $container->setDefinition('app.consumer', new ChildDefinition('app.abstract_consumer'));

        (new Psr18ClientTracingPass())->process($container);

        self::assertFalse($container->hasDefinition('app.psr18.otel'));
        self::assertSame(['app.psr18' => 'app.consumer'], $container->getParameter('open_telemetry.http_client.skipped.psr18'));
    }

    public function testDefinitionsNothingInstantiatesAreNotLoaded(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.template', (new Definition('Traceway\\OpenTelemetryBundle\\Tests\\Fixtures\\NeverLoadedConsumer'))->setAbstract(true));

        (new Psr18ClientTracingPass())->process($container);

        self::assertTrue($container->hasDefinition('app.psr18.otel'));
        self::assertFalse(class_exists('Traceway\\OpenTelemetryBundle\\Tests\\Fixtures\\NeverLoadedConsumer', false));
    }

    public function testControllerActionsCountAsInjectionPoints(): void
    {
        $container = $this->container(true);
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.controller', (new Definition(Psr18SetterConsumer::class))->addTag('controller.service_arguments'));

        (new Psr18ClientTracingPass())->process($container);

        self::assertFalse($container->hasDefinition('app.psr18.otel'));
    }

    public function testDecoratesAClientEveryServiceAsksForByTheInterface(): void
    {
        $container = $this->container(true);
        $container->setDefinition(PlainPsr18Client::class, new Definition(PlainPsr18Client::class));
        $container->setDefinition('app.consumer', (new Definition(Psr18InterfaceConsumer::class))->setArguments([new Reference(PlainPsr18Client::class)]));

        (new Psr18ClientTracingPass())->process($container);

        self::assertTrue($container->hasDefinition(PlainPsr18Client::class.'.otel'));
        self::assertSame([], $container->getParameter('open_telemetry.http_client.skipped.psr18'));
    }

    public function testResolvesParameterizedClassNames(): void
    {
        $container = $this->container(true);
        $container->setParameter('app.client_class', PlainPsr18Client::class);
        $container->setDefinition('app.psr18', new Definition('%app.client_class%'));

        (new Psr18ClientTracingPass())->process($container);

        self::assertTrue($container->hasDefinition('app.psr18.otel'));
    }

    public function testSkipsWhenDisabledOrParameterMissing(): void
    {
        $container = $this->container(false);
        $container->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));
        (new Psr18ClientTracingPass())->process($container);
        self::assertFalse($container->hasDefinition('app.psr18.otel'));

        $bare = new ContainerBuilder();
        $bare->setDefinition('app.psr18', new Definition(PlainPsr18Client::class));
        (new Psr18ClientTracingPass())->process($bare);
        self::assertFalse($bare->hasDefinition('app.psr18.otel'));
    }

    private function container(bool $enabled): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.http_client.psr18_enabled', $enabled);
        $container->setParameter('open_telemetry.tracer_name', 'test-tracer');
        $container->setParameter('open_telemetry.http_client_excluded_hosts', ['collector.internal']);

        return $container;
    }
}
