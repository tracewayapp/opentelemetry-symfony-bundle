<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/** @internal traces.http_client options shared by every HTTP client pass. */
trait ExcludedClientServicesTrait
{
    /** @return list<string> */
    private static function excludedServices(ContainerBuilder $container): array
    {
        if (!$container->hasParameter('open_telemetry.http_client.excluded_services')) {
            return [];
        }

        $ids = $container->getParameter('open_telemetry.http_client.excluded_services');

        return \is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }

    /** Passes the traces.http_client options every tracing decorator and middleware takes. */
    private static function applyClientOptions(ContainerBuilder $container, Definition $definition): void
    {
        if ($container->hasParameter('open_telemetry.baggage.enabled') && true === $container->getParameter('open_telemetry.baggage.enabled')) {
            $definition->setArgument('$baggage', new Reference('open_telemetry.baggage'));
        }
        foreach (['$capturedRequestHeaders' => 'captured_request_headers', '$capturedResponseHeaders' => 'captured_response_headers', '$propagateTo' => 'propagate_to'] as $argument => $option) {
            if ($container->hasParameter('open_telemetry.http_client.'.$option)) {
                $definition->setArgument($argument, $container->getParameter('open_telemetry.http_client.'.$option));
            }
        }
    }
}
