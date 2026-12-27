<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Profiling;

use Symfony\Component\HttpFoundation\Request;

interface ProfileLabelProviderInterface
{
    /**
     * Return low-cardinality labels. These are visible in the ingestion URL.
     *
     * @return array<string, string>
     */
    public function labels(Request $request): array;
}
