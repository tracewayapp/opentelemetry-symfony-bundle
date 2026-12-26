<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Sdk;

use OpenTelemetry\SDK\Common\Configuration\Parser\MapParser;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\SdkEnvironmentCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class ServiceNameCheck implements SdkEnvironmentCheckInterface
{
    public function name(): string
    {
        return 'service_name';
    }

    public function label(): string
    {
        return 'OTEL_SERVICE_NAME is set';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Sdk;
    }

    public function run(CheckContext $context): CheckResult
    {
        $serviceName = $context->env->get('OTEL_SERVICE_NAME');
        if (null !== $serviceName && 1 === preg_match('/^%[\w.() -]+%$/', $serviceName)) {
            return CheckResult::warning(
                $this->name(),
                \sprintf('OTEL_SERVICE_NAME is the placeholder "%s"', $serviceName),
                'Replace it with the name of your application (e.g. OTEL_SERVICE_NAME=checkout-api): every application that keeps the placeholder reports under the same name.',
                ['value' => $serviceName, 'source' => 'OTEL_SERVICE_NAME'],
            );
        }

        if (null !== $serviceName && '' !== trim($serviceName)) {
            return CheckResult::ok(
                $this->name(),
                \sprintf('OTEL_SERVICE_NAME = "%s"', $serviceName),
                ['value' => $serviceName, 'source' => 'OTEL_SERVICE_NAME'],
            );
        }

        try {
            $attributes = MapParser::parse($context->env->get('OTEL_RESOURCE_ATTRIBUTES') ?? '');
        } catch (\InvalidArgumentException) {
            // The parser's exception can contain the raw environment value.
            return CheckResult::error(
                $this->name(),
                'The SDK cannot parse OTEL_RESOURCE_ATTRIBUTES.',
                'Use comma-separated key=value pairs and set OTEL_SERVICE_NAME.',
            );
        }
        $name = $attributes['service.name'] ?? null;
        if (null === $serviceName && \is_string($name) && '' !== trim(urldecode($name))) {
            return CheckResult::ok(
                $this->name(),
                'service.name set via OTEL_RESOURCE_ATTRIBUTES',
                ['source' => 'OTEL_RESOURCE_ATTRIBUTES'],
            );
        }

        return CheckResult::error(
            $this->name(),
            'OTEL_SERVICE_NAME is not set (traces will be attributed to "unknown_service")',
            'Set OTEL_SERVICE_NAME to your application name (e.g. OTEL_SERVICE_NAME=checkout-api) or include "service.name=..." in OTEL_RESOURCE_ATTRIBUTES.',
        );
    }
}
