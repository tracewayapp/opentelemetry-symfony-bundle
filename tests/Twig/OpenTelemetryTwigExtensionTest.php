<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Twig;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\Context\Context;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Traceway\OpenTelemetryBundle\EventSubscriber\OpenTelemetrySubscriber;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Twig\OpenTelemetryTwigExtension;
use Twig\Environment;
use Twig\Extension\ProfilerExtension;
use Twig\Loader\ArrayLoader;
use Twig\Profiler\Profile;

final class OpenTelemetryTwigExtensionTest extends TestCase
{
    use OTelTestTrait;

    private OpenTelemetryTwigExtension $extension;

    protected function setUp(): void
    {
        $this->setUpOTel();
        $this->extension = new OpenTelemetryTwigExtension();
    }

    protected function tearDown(): void
    {
        $this->tearDownOTel();
    }

    public function testInactiveExtensionSkipsBothCompiledAndLegacyTemplates(): void
    {
        $switch = $this->createMock(InstrumentationSwitchInterface::class);
        $switch->expects(self::never())->method('isActive');
        $extension = new OpenTelemetryTwigExtension(active: false, switch: $switch);
        $twig = new Environment(new ArrayLoader(['inactive' => '{{ answer }}']));
        $twig->addExtension($extension);
        self::assertSame('42', $twig->render('inactive', ['answer' => 42]));
        $profile = new Profile('legacy', Profile::TEMPLATE, 'legacy');
        $extension->enter($profile);
        $extension->leave($profile);
        self::assertSame([], $this->exporter->getSpans());
    }

    public function testSwitchIsEvaluatedForEveryRenderAndRecoversAfterAnException(): void
    {
        $render = 0;
        $switch = $this->createMock(InstrumentationSwitchInterface::class);
        $switch->expects(self::exactly(3))->method('isActive')->with('twig', 'render')
            ->willReturnCallback(static function () use (&$render): bool {
                return match (++$render) {
                    1 => false,
                    2 => throw new \LogicException('Unavailable'),
                    3 => true,
                };
            });
        $twig = new Environment(new ArrayLoader(['switchable' => '{{ answer }}']));
        $twig->addExtension(new OpenTelemetryTwigExtension(switch: $switch));
        $template = $twig->load('switchable');
        $context = Context::getCurrent();
        foreach ([1, 2, 3] as $answer) {
            self::assertSame((string) $answer, $template->render(['answer' => $answer]));
            self::assertSame($context, Context::getCurrent());
        }
        self::assertCount(1, $this->exporter->getSpans());
    }

    public function testSuspendedSwitchDoesNotSuppressAnotherFiber(): void
    {
        $switch = $this->createStub(InstrumentationSwitchInterface::class);
        $switch->method('isActive')->willReturnCallback(static function (): bool {
            return \Fiber::suspend('checking');
        });
        $extension = new OpenTelemetryTwigExtension(switch: $switch);
        $render = FiberContext::wrap(static fn (string $name) => $extension->startTemplate($name)?->end());
        $first = new \Fiber($render);
        $second = new \Fiber($render);
        self::assertSame('checking', $first->start('first'));
        self::assertSame('checking', $second->start('second'));
        $first->resume(false);
        $second->resume(true);

        self::assertCount(1, $this->exporter->getSpans());
        self::assertSame('twig.render second', $this->exporter->getSpans()[0]->getName());
        self::assertNull(Context::storage()->scope());
    }

    public function testTemplateRenderCreatesSpan(): void
    {
        $profile = new Profile('home.html.twig', Profile::TEMPLATE, 'home.html.twig');

        $this->extension->enter($profile);
        $this->extension->leave($profile);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('twig.render home.html.twig', $spans[0]->getName());
        self::assertSame(SpanKind::KIND_INTERNAL, $spans[0]->getKind());

        $attrs = $spans[0]->getAttributes()->toArray();
        self::assertSame('home.html.twig', $attrs['twig.template']);
    }

    public function testBlockDoesNotCreateSpan(): void
    {
        $profile = new Profile('base.html.twig', Profile::BLOCK, 'content');

        $this->extension->enter($profile);
        $this->extension->leave($profile);

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testMacroDoesNotCreateSpan(): void
    {
        $profile = new Profile('macros.html.twig', Profile::MACRO, 'render_button');

        $this->extension->enter($profile);
        $this->extension->leave($profile);

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testNestedTemplatesCreateParentChildSpans(): void
    {
        $outerProfile = new Profile('layout.html.twig', Profile::TEMPLATE, 'layout.html.twig');
        $innerProfile = new Profile('header.html.twig', Profile::TEMPLATE, 'header.html.twig');

        $this->extension->enter($outerProfile);
        $this->extension->enter($innerProfile);
        $this->extension->leave($innerProfile);
        $this->extension->leave($outerProfile);

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);

        self::assertSame('twig.render header.html.twig', $spans[0]->getName());
        self::assertSame('twig.render layout.html.twig', $spans[1]->getName());

        $outerSpanId = $spans[1]->getSpanId();
        $innerParentSpanId = $spans[0]->getParentSpanId();
        self::assertSame($outerSpanId, $innerParentSpanId);
    }

    public function testBlocksBetweenTemplatesIgnored(): void
    {
        $templateProfile = new Profile('page.html.twig', Profile::TEMPLATE, 'page.html.twig');
        $blockProfile = new Profile('page.html.twig', Profile::BLOCK, 'sidebar');

        $this->extension->enter($templateProfile);
        $this->extension->enter($blockProfile);
        $this->extension->leave($blockProfile);
        $this->extension->leave($templateProfile);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('twig.render page.html.twig', $spans[0]->getName());
    }

    public function testLeaveWithoutEnterIsNoop(): void
    {
        $profile = new Profile('orphan.html.twig', Profile::TEMPLATE, 'orphan.html.twig');

        $this->extension->leave($profile);

        self::assertEmpty($this->exporter->getSpans());
    }

    public function testCustomTracerName(): void
    {
        $extension = new OpenTelemetryTwigExtension('my-app');
        $profile = new Profile('test.html.twig', Profile::TEMPLATE, 'test.html.twig');

        $extension->enter($profile);
        $extension->leave($profile);

        $spans = $this->exporter->getSpans();
        self::assertSame('my-app', $spans[0]->getInstrumentationScope()->getName());
    }

    public function testCompiledTemplatesPreserveNestingWithoutProfilingBlocksAndMacros(): void
    {
        $twig = new Environment(new ArrayLoader([
            'layout' => '{% block body %}{% endblock %}',
            'page' => '{% extends "layout" %}{% block body %}{% include "row" %}{% endblock %}',
            'row' => '{% macro label() %}OK{% endmacro %}{{ _self.label() }}',
        ]));
        $twig->addExtension($this->extension);

        self::assertSame('OK', $twig->render('page'));
        $spans = $this->exporter->getSpans();
        self::assertCount(3, $spans);
        self::assertSame('twig.render row', $spans[0]->getName());
        self::assertSame('twig.render layout', $spans[1]->getName());
        self::assertSame('twig.render page', $spans[2]->getName());
        self::assertSame($spans[1]->getSpanId(), $spans[0]->getParentSpanId());
        self::assertSame($spans[2]->getSpanId(), $spans[1]->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }

    public function testCompiledTemplatesCanRunAlongsideTheTwigProfiler(): void
    {
        $profile = new Profile();
        $twig = new Environment(new ArrayLoader(['profiled' => '{% block content %}Hello{% endblock %}']), ['use_yield' => true]);
        $twig->addExtension(new ProfilerExtension($profile));
        $twig->addExtension($this->extension);

        self::assertSame('Hello', $twig->render('profiled'));
        self::assertSame('profiled', $profile->getProfiles()[0]->getTemplate());
        self::assertTrue($profile->getProfiles()[0]->getProfiles()[0]->isBlock());
        self::assertCount(1, $this->exporter->getSpans());
        self::assertNull(Context::storage()->scope());
    }

    public function testCompiledTemplateReleasesItsScopeEvenWhenRenderingFails(): void
    {
        $twig = new Environment(new ArrayLoader(['broken' => '{{ missing }}']), ['strict_variables' => true]);
        $twig->addExtension($this->extension);
        try {
            $twig->render('broken');
            self::fail('Expected a missing variable');
        } catch (\Twig\Error\RuntimeError $e) {
            self::assertStringContainsString('missing', $e->getMessage());
        }

        self::assertNull(Context::storage()->scope());
        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, $spans[0]->getStatus()->getCode());
    }

    public function testDestructorDrainsSpansWhenLeaveNeverCalled(): void
    {
        $extension = new OpenTelemetryTwigExtension();

        $outer = new Profile('layout.html.twig', Profile::TEMPLATE, 'layout.html.twig');
        $inner = new Profile('header.html.twig', Profile::TEMPLATE, 'header.html.twig');

        $extension->enter($outer);
        $extension->enter($inner);

        unset($extension);

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
    }

    public function testExcludedTemplatesAreSkipped(): void
    {
        $extension = new OpenTelemetryTwigExtension('opentelemetry-symfony', ['@WebProfiler/', '@Debug/']);

        $excluded = new Profile('@WebProfiler/profiler/layout.html.twig', Profile::TEMPLATE, '@WebProfiler/profiler/layout.html.twig');
        $included = new Profile('home.html.twig', Profile::TEMPLATE, 'home.html.twig');

        $extension->enter($excluded);
        $extension->leave($excluded);

        $extension->enter($included);
        $extension->leave($included);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('twig.render home.html.twig', $spans[0]->getName());
    }

    public function testExcludedTemplatesPrefixMatching(): void
    {
        $extension = new OpenTelemetryTwigExtension('opentelemetry-symfony', ['@Debug/']);

        $debugTemplate = new Profile('@Debug/exception.html.twig', Profile::TEMPLATE, '@Debug/exception.html.twig');
        $regularTemplate = new Profile('debug_page.html.twig', Profile::TEMPLATE, 'debug_page.html.twig');

        $extension->enter($debugTemplate);
        $extension->leave($debugTemplate);

        $extension->enter($regularTemplate);
        $extension->leave($regularTemplate);

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('twig.render debug_page.html.twig', $spans[0]->getName());
    }

    public function testResetDrainsOrphanedSpans(): void
    {
        $profile = new Profile('page.html.twig', Profile::TEMPLATE, 'page.html.twig');

        $this->extension->enter($profile);
        $this->extension->reset();

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('twig.render page.html.twig', $spans[0]->getName());
    }

    public function testResetAllowsNewSpansAfterwards(): void
    {
        $first = new Profile('old.html.twig', Profile::TEMPLATE, 'old.html.twig');
        $this->extension->enter($first);
        $this->extension->reset();

        $second = new Profile('new.html.twig', Profile::TEMPLATE, 'new.html.twig');
        $this->extension->enter($second);
        $this->extension->leave($second);

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertSame('twig.render old.html.twig', $spans[0]->getName());
        self::assertSame('twig.render new.html.twig', $spans[1]->getName());
    }

    public function testSplObjectIdMatchingHandlesDuplicateTemplateNames(): void
    {
        $first = new Profile('partial.html.twig', Profile::TEMPLATE, 'partial.html.twig');
        $second = new Profile('partial.html.twig', Profile::TEMPLATE, 'partial.html.twig');

        $this->extension->enter($first);
        $this->extension->enter($second);
        $this->extension->leave($second);
        $this->extension->leave($first);

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);
        self::assertSame('twig.render partial.html.twig', $spans[0]->getName());
        self::assertSame('twig.render partial.html.twig', $spans[1]->getName());
    }

    public function testThrowingInnerTemplateOrphanClosedByOuterLeave(): void
    {
        $outer = new Profile('layout.html.twig', Profile::TEMPLATE, 'layout.html.twig');
        $inner = new Profile('broken.html.twig', Profile::TEMPLATE, 'broken.html.twig');

        // Inner template throws: Twig's profiler hooks skip its leave().
        $this->extension->enter($outer);
        $this->extension->enter($inner);
        $this->extension->leave($outer);

        $spans = $this->exporter->getSpans();
        self::assertCount(2, $spans);

        $innerSpan = $spans[0];
        $outerSpan = $spans[1];

        self::assertSame('twig.render broken.html.twig', $innerSpan->getName());
        self::assertSame(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, $innerSpan->getStatus()->getCode());

        self::assertSame('twig.render layout.html.twig', $outerSpan->getName());
        self::assertSame(\OpenTelemetry\API\Trace\StatusCode::STATUS_UNSET, $outerSpan->getStatus()->getCode());

        // The orphan's span must still be a child of the outer span.
        self::assertSame($outerSpan->getSpanId(), $innerSpan->getParentSpanId());
    }

    public function testResetDrainsRootOrphan(): void
    {
        $profile = new Profile('crash.html.twig', Profile::TEMPLATE, 'crash.html.twig');

        $this->extension->enter($profile);
        $this->extension->reset();

        $spans = $this->exporter->getSpans();
        self::assertCount(1, $spans);
        self::assertSame(\OpenTelemetry\API\Trace\StatusCode::STATUS_UNSET, $spans[0]->getStatus()->getCode());
    }

    public function testThrowingTopLevelTemplateIsClosedBeforeTheErrorPageIsRendered(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new OpenTelemetrySubscriber());
        $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event): void {
            Globals::tracerProvider()->getTracer('app')->spanBuilder('error page')->startSpan()->end();
            $event->setResponse(new Response('', 500));
        }, -128);
        $kernel = new HttpKernel($dispatcher, new ControllerResolver());
        $request = Request::create('/');
        $request->attributes->set('_controller', function (): never {
            $this->extension->enter(new Profile('page.html.twig', Profile::TEMPLATE, 'page.html.twig'));

            throw new \RuntimeException('boom');
        });

        $kernel->terminate($request, $kernel->handle($request));

        [$template, $errorPage, $server] = $this->exporter->getSpans();
        self::assertSame('twig.render page.html.twig', $template->getName());
        self::assertSame(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, $template->getStatus()->getCode());
        self::assertSame($server->getSpanId(), $template->getParentSpanId());
        self::assertSame($server->getSpanId(), $errorPage->getParentSpanId());
        self::assertNull(Context::storage()->scope());
    }
}
