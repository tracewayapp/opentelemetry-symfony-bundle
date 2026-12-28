<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\XRay;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\XRay\XRayBootstrapper;

final class MissingXRayDependencyTest extends TestCase
{
    public function testConstructorThrowsWhenContribAwsMissing(): void
    {
        if (InstalledVersions::isInstalled('open-telemetry/contrib-aws')) {
            self::markTestSkipped('This test requires an installation without open-telemetry/contrib-aws.');
        }

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('composer require open-telemetry/contrib-aws');
        new XRayBootstrapper('xray', 'default');
    }
}
