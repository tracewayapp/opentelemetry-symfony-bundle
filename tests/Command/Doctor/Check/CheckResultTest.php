<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Check;

use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;

final class CheckResultTest extends TestCase
{
    public function testSanitizesRemediationAndArraysOfDetails(): void
    {
        $url = 'https://collector/path?token=private';
        $result = CheckResult::warning('endpoint', 'Check the URL', 'Check '.$url, ['urls' => [$url, 42, null]]);

        self::assertSame('Check https://collector/path?token=REDACTED', $result->remediation);
        self::assertSame(['https://collector/path?token=REDACTED', 42, null], $result->details['urls']);
    }

    public function testCredentialsOfAnEndpointStayOutOfTheReport(): void
    {
        $result = CheckResult::ok('endpoint', 'Endpoint = https://user:hunter2@collector:4318', ['endpoint' => 'https://user:hunter2@collector:4318', 'elapsed_ms' => 3]);

        self::assertSame('Endpoint = https://REDACTED:REDACTED@collector:4318', $result->message);
        self::assertSame(['endpoint' => 'https://REDACTED:REDACTED@collector:4318', 'elapsed_ms' => 3], $result->details);
    }
}
