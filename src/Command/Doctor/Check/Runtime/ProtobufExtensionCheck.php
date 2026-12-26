<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Runtime;

use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class ProtobufExtensionCheck implements CheckInterface
{
    public function name(): string
    {
        return 'protobuf_extension';
    }

    public function label(): string
    {
        return 'ext-protobuf availability';
    }

    public function group(): CheckGroup
    {
        return CheckGroup::Runtime;
    }

    public function run(CheckContext $context): CheckResult
    {
        $protocol = $context->env->get('OTEL_EXPORTER_OTLP_TRACES_PROTOCOL')
            ?? $context->env->get('OTEL_EXPORTER_OTLP_PROTOCOL')
            ?? 'http/protobuf';

        if (\extension_loaded('protobuf')) {
            return CheckResult::ok(
                $this->name(),
                \sprintf('ext-protobuf loaded (protocol: %s)', $protocol),
                ['protocol' => $protocol, 'loaded' => true],
            );
        }

        // The SDK builds http/json from protobuf messages too, so the extension speeds up every protocol.
        if (!\in_array($protocol, ['http/protobuf', 'grpc'], true)) {
            return CheckResult::info(
                $this->name(),
                \sprintf('ext-protobuf not loaded: every export is serialized in PHP, %s included, about 30 times slower than with the extension (pecl install protobuf)', $protocol),
                ['protocol' => $protocol, 'loaded' => false],
            );
        }

        return CheckResult::warning(
            $this->name(),
            \sprintf('ext-protobuf not loaded but protocol is %s', $protocol),
            'Install ext-protobuf (pecl install protobuf), or use http/json: without the extension every export is serialized in PHP, and http/json is the cheaper of the two.',
            ['protocol' => $protocol, 'loaded' => false],
        );
    }
}
