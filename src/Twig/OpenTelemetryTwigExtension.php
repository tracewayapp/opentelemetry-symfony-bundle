<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Twig;

use OpenTelemetry\Context\Context;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\Instrumentation\SwitchDecision;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Twig\Extension\AbstractExtension;
use Twig\Profiler\Profile;

/**
 * Creates one INTERNAL span per rendered template. Compiled templates keep
 * the span in a local variable, so rendering does not need a profiler tree.
 */
final class OpenTelemetryTwigExtension extends AbstractExtension implements ResetInterface
{
    use TracerAwareTrait;

    /** @var \WeakMap<Profile, OpenSpan>|null Only used by older compiled templates. */
    private ?\WeakMap $spans = null;

    /** @var string[] */
    private readonly array $excludedTemplates;

    /**
     * @param string[] $excludedTemplates Template name prefixes to skip (e.g. @WebProfiler/, @Debug/)
     */
    public function __construct(
        private readonly string $tracerName = 'opentelemetry-symfony',
        array $excludedTemplates = [],
        private readonly bool $active = true,
        private readonly ?InstrumentationSwitchInterface $switch = null,
    ) {
        $this->excludedTemplates = array_values($excludedTemplates);
    }

    public function __destruct()
    {
        OpenSpan::drain($this);
    }

    /**
     * @return list<TemplateTracingVisitor>
     */
    public function getNodeVisitors(): array
    {
        return [new TemplateTracingVisitor()];
    }

    public function reset(): void
    {
        OpenSpan::drain($this);
        $this->spans = null;
        $this->resetTracer();
    }

    /** @internal Called by compiled Twig templates. */
    public function startTemplate(string $template): ?OpenSpan
    {
        if (!$this->active || ([] !== $this->excludedTemplates && $this->isExcluded($template)) || (null !== \Fiber::getCurrent() && FiberContext::isUnbound())) {
            return null;
        }

        $parent = Context::getCurrent();
        if (SampledOut::skipChild($parent) || (null !== $this->switch && !SwitchDecision::allows($this->switch, 'twig', 'render'))) {
            return null;
        }

        if (!($tracer = $this->tracer ?? $this->getTracer())->isEnabled()) {
            return null;
        }

        $span = $tracer->spanBuilder('twig.render '.$template)
            ->setParent($parent)
            ->setAttribute('twig.template', $template)
            ->startSpan();

        return OpenSpan::activate($this, $span, abandonedMessage: 'Template rendering did not complete', parent: $parent);
    }

    /** Kept for templates compiled with the profiler visitor before an upgrade. */
    public function enter(Profile $profile): void
    {
        if ($profile->isTemplate() && null !== ($open = $this->startTemplate($profile->getTemplate()))) {
            $this->spans ??= new \WeakMap();
            $this->spans[$profile] = $open;
        }
    }

    public function leave(Profile $profile): void
    {
        if (!isset($this->spans[$profile])) {
            return;
        }

        $open = $this->spans[$profile];
        unset($this->spans[$profile]);
        $open->end();
    }

    private function isExcluded(string $templateName): bool
    {
        foreach ($this->excludedTemplates as $prefix) {
            if (str_starts_with($templateName, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
