<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Instrumentation;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanContext;
use OpenTelemetry\API\Trace\TraceFlags;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SamplingResult;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Traceway\OpenTelemetryBundle\Cache\TraceableCachePool;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\TraceableMiddleware;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\Tracing;
use Traceway\OpenTelemetryBundle\Twig\OpenTelemetryTwigExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class SampledOutTest extends TestCase
{
    protected function tearDown(): void
    {
        SampledOut::expectOwnSampler(false);
        Globals::reset();
    }

    public function testLocalDropIsWeakAndDoesNotAffectAnotherContext(): void
    {
        $trace = str_repeat('1', 32);
        $span = str_repeat('2', 16);
        $root = Context::getRoot();
        $dropped = Span::wrap(SpanContext::create($trace, $span))->storeInContext($root);
        $weak = \WeakReference::create($dropped);
        self::assertTrue(SampledOut::skipChild($dropped));
        self::assertTrue(SampledOut::skipChild($dropped, true));
        $scope = $dropped->activate();
        try {
            self::assertTrue(SampledOut::isCurrent());
        } finally {
            $scope->detach();
            unset($scope);
        }
        self::assertFalse(SampledOut::isCurrent());

        $remote = Span::wrap(SpanContext::createFromRemoteParent($trace, $span))->storeInContext($root);
        $sampled = Span::wrap(SpanContext::create($trace, $span, TraceFlags::SAMPLED))->storeInContext($root);
        self::assertFalse(SampledOut::skipChild($remote, true));
        self::assertFalse(SampledOut::skipChild($sampled, true));
        self::assertFalse(SampledOut::skipChild($root));
        self::assertTrue(SampledOut::skipChild($root, true));
        unset($dropped);
        self::assertNull($weak->get());
    }

    public function testCustomSamplerCanOverrideAPreviousDropInTheSameContext(): void
    {
        $parent = Span::wrap(SpanContext::create(str_repeat('a', 32), str_repeat('b', 16)));
        $context = $parent->storeInContext(Context::getRoot());
        self::assertTrue(SampledOut::skipChild($context));
        SampledOut::expectOwnSampler(true);
        self::assertFalse(SampledOut::skipChild($context));
        SampledOut::expectOwnSampler(false);
        self::assertTrue(SampledOut::skipChild($context));
    }

    #[RequiresPhpExtension('pdo_sqlite')]
    public function testNoSpanIsBuiltBelowOneThatWasSampledOut(): void
    {
        $dropAll = new class implements SamplerInterface {
            /** @var list<string> */
            public array $asked = [];

            public function shouldSample(ContextInterface $parentContext, string $traceId, string $spanName, int $spanKind, AttributesInterface $attributes, array $links): SamplingResult
            {
                $this->asked[] = $spanName;

                return new SamplingResult(SamplingResult::DROP);
            }

            public function getDescription(): string
            {
                return 'DropAll';
            }
        };
        $provider = new TracerProvider(null, new ParentBased($dropAll, localParentNotSampler: $dropAll));
        Globals::reset();
        Globals::registerInitializer(static fn (Configurator $configurator) => $configurator->withTracerProvider($provider));

        $configuration = new Configuration();
        $configuration->setMiddlewares([new TraceableMiddleware()]);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $configuration);
        $twig = new Environment(new ArrayLoader(['page' => 'ok']));
        $twig->addExtension(new OpenTelemetryTwigExtension());
        $cache = new TraceableCachePool(new ArrayAdapter(), 'test', 'cache.app');

        (new Tracing())->trace('root', static function () use ($connection, $twig, $cache): void {
            $connection->executeQuery('SELECT 1');
            $twig->render('page');
            $cache->get('key', static fn (): string => 'value');
        });

        self::assertSame(['root'], $dropAll->asked);
    }
}
