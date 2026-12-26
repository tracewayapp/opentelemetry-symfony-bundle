<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check\Runtime;

use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\SdkEnvironmentCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Support\CheckContext;

final class ProtobufExtensionCheck implements SdkEnvironmentCheckInterface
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
        $protocols = $context->otlpProtocols();
        if ([] === $protocols) {
            return CheckResult::skipped($this->name(), 'No signal uses an OTLP transport.');
        }

        $binary = array_intersect($protocols, ['http/protobuf', 'grpc']);
        $protocol = [] === $binary ? reset($protocols) : reset($binary);
        $details = ['protocol' => $protocol, 'protocols' => $protocols, 'loaded' => \extension_loaded('protobuf')];

        if ($details['loaded']) {
            return CheckResult::ok(
                $this->name(),
                \sprintf('ext-protobuf loaded (protocol: %s)', $protocol),
                $details,
            );
        }

        // The SDK builds http/json from protobuf messages too, so the extension speeds up every protocol.
        if ([] === $binary) {
            return CheckResult::info(
                $this->name(),
                \sprintf('ext-protobuf not loaded: every export is serialized in PHP, %s included, about 30 times slower than with the extension (pecl install protobuf)', $protocol),
                $details,
            );
        }

        return CheckResult::warning(
            $this->name(),
            \sprintf('ext-protobuf is missing for %s (%s).', implode(', ', array_keys($binary)), implode(', ', array_unique($binary))),
            'Install ext-protobuf (pecl install protobuf), or use http/json: without the extension every export is serialized in PHP, and http/json is the cheaper of the two.',
            $details,
        );
    }
}
