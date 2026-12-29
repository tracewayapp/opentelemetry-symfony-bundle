<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Profiling;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Profiling\ProfileLabelProviderInterface;
use Traceway\OpenTelemetryBundle\Profiling\ProfileLabels;
use Traceway\OpenTelemetryBundle\Tests\OTelTestTrait;
use Traceway\OpenTelemetryBundle\Util\Redaction;

final class ProfileLabelsTest extends TestCase
{
    use OTelTestTrait;

    public function testLabelsObeyPrivacyRulesAndCannotAlterThePyroscopeSeries(): void
    {
        $labels = [
            'region' => 'eu-west-1', 'route' => 'shop.index', 'version' => 'v2', 'feature_name' => '_cart',
            'token' => 'credential', 'x_api_key' => 'credential', 'X_TRACEWAY_DIAGNOSTICS' => 'credential', 'customer' => 'redacted', 'span_id' => 'id', 'TRACEID' => 'id',
            'service_name' => 'overwrite', '__name__' => 'overwrite', 'userId' => 'private',
            'foo=bar' => 'broken', 'injection' => 'ok,app=broken', 'line' => "abc\n",
            'email' => 'x@example.com', 'secret' => 'hide', 'path' => '/api/orders/42',
            'query' => 'value}', 'id' => str_repeat('a', 16), 'uuid' => str_repeat('B', 32),
            'bad' => [], 'empty' => '', str_repeat('k', 33) => 'no', 'oversized' => str_repeat('v', 65), 1 => 'no',
        ];
        Redaction::configure(['customer']);
        try {
            self::assertSame(\array_slice($labels, 0, 4), ProfileLabels::collect(Request::create('/'), [
                $this->provider($labels), $this->provider(['region' => 'ignored']),
            ]));
        } finally {
            Redaction::configure([]);
        }
    }

    public function testCredentialAliasesNeverReachTheUploadUrl(): void
    {
        $provider = $this->provider([
            'clientSecret' => 'value', 'accessToken' => 'value', 'refreshToken' => 'value',
            'IdToken' => 'value', 'XApiKey' => 'value', 'X_TRACEWAY_DIAGNOSTICS' => 'value',
            'accountCode' => 'value', 'region' => 'eu',
        ]);
        Redaction::configure(['account_code']);
        try {
            self::assertSame(['region' => 'eu'], ProfileLabels::collect(Request::create('/'), [$provider]));
        } finally {
            Redaction::configure([]);
        }
    }

    public function testBoundsWorkAndStopsResolvingProvidersOnceTheBudgetIsReached(): void
    {
        $valid = [];
        $invalid = [];
        for ($i = 0; $i < 32; ++$i) {
            $valid['k'.$i] = 'value';
            $invalid['!'.$i] = 'invalid';
        }
        $unused = $this->createMock(ProfileLabelProviderInterface::class);
        $unused->expects(self::never())->method('labels');
        $request = Request::create('/');
        self::assertSame(\array_slice($valid, 0, 8), ProfileLabels::collect($request, [$this->provider($valid), $unused]));
        self::assertSame([], ProfileLabels::collect($request, [$this->provider($invalid), $unused]));
    }

    public function testProviderAndConstructionFailuresPreserveTheOtherLabels(): void
    {
        $this->setUpOTel();
        Health::configure('test');
        $providers = function (): iterable {
            $broken = $this->createStub(ProfileLabelProviderInterface::class);
            $broken->method('labels')->willThrowException(new \RuntimeException('sensitive data'));
            yield $broken;
            yield $this->provider(['component' => 'catalog']);
            throw new \RuntimeException('constructor failed');
        };
        try {
            self::assertSame(['component' => 'catalog'], ProfileLabels::collect(Request::create('/'), $providers()));
            $points = $this->collectMetrics()['traceway.instrumentation.events']->data->dataPoints;
            self::assertCount(1, $points);
            self::assertSame(['traceway.reason' => 'profile.labels.failure'], $points[0]->attributes->toArray());
            self::assertSame(2, $points[0]->value);
        } finally {
            Health::configure(null);
            $this->tearDownOTel();
        }
    }

    private function provider(array $values): ProfileLabelProviderInterface
    {
        $provider = $this->createStub(ProfileLabelProviderInterface::class);
        $provider->method('labels')->willReturn($values);

        return $provider;
    }
}
