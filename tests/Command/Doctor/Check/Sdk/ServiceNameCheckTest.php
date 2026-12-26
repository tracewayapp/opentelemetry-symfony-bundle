<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Check\Sdk;

use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Sdk\ServiceNameCheck;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\Status;
use Traceway\OpenTelemetryBundle\Tests\Command\Doctor\Support\CheckTestHelper;

final class ServiceNameCheckTest extends TestCase
{
    public function testResourceNameMustBeAnExactNonemptyKeyInAValidMap(): void
    {
        foreach (['other.service.name=shop', 'service.name=   ', 'service.name=shop,broken', 'service.name=%20'] as $value) {
            $result = (new ServiceNameCheck())->run(CheckTestHelper::context(['OTEL_RESOURCE_ATTRIBUTES' => $value]));
            self::assertSame(Status::Error, $result->status, $value);
        }

        $result = (new ServiceNameCheck())->run(CheckTestHelper::context(['OTEL_RESOURCE_ATTRIBUTES' => 'service.name = shop']));
        self::assertSame(Status::Ok, $result->status);
    }

    public function testErrorWhenUnset(): void
    {
        $result = (new ServiceNameCheck())->run(CheckTestHelper::context([]));

        self::assertSame(Status::Error, $result->status);
        self::assertStringContainsString('unknown_service', $result->message);
        self::assertNotNull($result->remediation);
    }

    public function testOkWhenSet(): void
    {
        $result = (new ServiceNameCheck())->run(CheckTestHelper::context([
            'OTEL_SERVICE_NAME' => 'checkout-api',
        ]));

        self::assertSame(Status::Ok, $result->status);
        self::assertStringContainsString('checkout-api', $result->message);
        self::assertSame('checkout-api', $result->details['value']);
    }

    public function testWarnsAboutAPlaceholderNobodyReplaced(): void
    {
        // What the Flex recipe wrote to .env: Flex expands no such placeholder.
        $result = (new ServiceNameCheck())->run(CheckTestHelper::context([
            'OTEL_SERVICE_NAME' => '%project_name%',
        ]));

        self::assertSame(Status::Warning, $result->status);
        self::assertStringContainsString('%project_name%', $result->message);
        self::assertNotNull($result->remediation);
    }

    public function testAPercentSignInANameIsNoPlaceholder(): void
    {
        $result = (new ServiceNameCheck())->run(CheckTestHelper::context([
            'OTEL_SERVICE_NAME' => 'checkout 100%',
        ]));

        self::assertSame(Status::Ok, $result->status);
    }

    public function testOkWhenSetViaResourceAttributes(): void
    {
        $result = (new ServiceNameCheck())->run(CheckTestHelper::context([
            'OTEL_RESOURCE_ATTRIBUTES' => 'service.version=1.0,service.name=billing,deployment.environment=prod',
        ]));

        self::assertSame(Status::Ok, $result->status);
        self::assertSame('OTEL_RESOURCE_ATTRIBUTES', $result->details['source']);
    }
}
