<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Twig;

use Traceway\OpenTelemetryBundle\Util\CurrentTrace;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Lets templates name the current trace: an error page its id, a layout the parent for browser instrumentation.
 */
final class TraceExtension extends AbstractExtension
{
    public function __construct(
        private readonly CurrentTrace $trace,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('trace_id', $this->trace->id(...)),
            new TwigFunction('trace_url', $this->trace->url(...)),
            new TwigFunction('trace_meta', $this->trace->metaTag(...), ['is_safe' => ['html']]),
        ];
    }
}
