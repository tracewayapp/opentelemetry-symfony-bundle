<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Check\Bundle;

use Composer\InstalledVersions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Bundle\XRayDependencyCheck;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Status;
use Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Support\CheckTestHelper;

final class XRayDependencyCheckTest extends TestCase
{
    public function testSkippedWhenW3cAndDefault(): void
    {
        $result = (new XRayDependencyCheck())->run(CheckTestHelper::context(
            params: [
                'open_telemetry.traces.propagator' => 'w3c',
                'open_telemetry.traces.id_generator' => 'default',
            ],
        ));

        self::assertSame(Status::Skipped, $result->status);
    }

    public static function xrayConfigurations(): iterable
    {
        yield 'X-Ray propagator' => ['xray', 'default'];
        yield 'X-Ray ID generator' => ['w3c', 'xray'];
        yield 'dual propagation' => ['w3c+xray', 'default'];
    }

    #[DataProvider('xrayConfigurations')]
    public function testReportsWhetherTheRequiredPackageIsInstalled(string $propagator, string $generator): void
    {
        $result = (new XRayDependencyCheck())->run(CheckTestHelper::context(
            params: [
                'open_telemetry.traces.propagator' => $propagator,
                'open_telemetry.traces.id_generator' => $generator,
            ],
        ));

        if (!InstalledVersions::isInstalled('open-telemetry/contrib-aws')) {
            self::assertSame(Status::Error, $result->status);
            self::assertStringContainsString('composer require open-telemetry/contrib-aws', (string) $result->remediation);

            return;
        }

        self::assertSame(Status::Ok, $result->status);
        self::assertStringContainsString('xray', $result->message);
    }
}
