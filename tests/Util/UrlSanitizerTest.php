<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\Util;

use PHPUnit\Framework\TestCase;
use Traceway\OpenTelemetryBundle\Util\UrlSanitizer;

final class UrlSanitizerTest extends TestCase
{
    public function testCredentialsRedacted(): void
    {
        self::assertSame(
            'https://REDACTED:REDACTED@example.com/path',
            UrlSanitizer::sanitizeUrl('https://user:pass@example.com/path'),
        );
    }

    public function testUserOnlyCredentialRedacted(): void
    {
        self::assertSame(
            'https://REDACTED:REDACTED@example.com/',
            UrlSanitizer::sanitizeUrl('https://token@example.com/'),
        );
    }

    public function testUrlWithoutCredentialsUnchanged(): void
    {
        self::assertSame(
            'https://example.com/path?page=2',
            UrlSanitizer::sanitizeUrl('https://example.com/path?page=2'),
        );
    }

    public function testSensitiveQueryParamsRedactedInUrl(): void
    {
        self::assertSame(
            'https://example.com/file?sig=REDACTED&page=2',
            UrlSanitizer::sanitizeUrl('https://example.com/file?sig=abc123&page=2'),
        );
    }

    public function testAllSemconvSensitiveParamsRedacted(): void
    {
        self::assertSame(
            'X-Amz-Signature=REDACTED&X-Amz-Credential=REDACTED&X-Amz-Security-Token=REDACTED&sig=REDACTED&X-Goog-Signature=REDACTED',
            UrlSanitizer::sanitizeQuery('X-Amz-Signature=s3cr3t&X-Amz-Credential=AKIA123&X-Amz-Security-Token=tok&sig=abc&X-Goog-Signature=xyz'),
        );
    }

    public function testSigV2ParamsRedacted(): void
    {
        self::assertSame(
            'AWSAccessKeyId=REDACTED&Expires=1141889120&Signature=REDACTED',
            UrlSanitizer::sanitizeQuery('AWSAccessKeyId=AKIAIOSFODNN7&Expires=1141889120&Signature=vjbyPxybdZaNmGa%2ByT272YEAiv4%3D'),
        );
    }

    public function testProtocolRelativeCredentialsRedacted(): void
    {
        self::assertSame(
            '//REDACTED:REDACTED@example.com/path',
            UrlSanitizer::sanitizeUrl('//user:pass@example.com/path'),
        );
    }

    public function testUserinfoContainingAtSignFullyRedacted(): void
    {
        self::assertSame(
            'https://REDACTED:REDACTED@example.com/path',
            UrlSanitizer::sanitizeUrl('https://user:p@ss@example.com/path'),
        );
    }

    public function testIpv6CredentialsRedacted(): void
    {
        self::assertSame(
            'https://REDACTED:REDACTED@[::1]:8080/path',
            UrlSanitizer::sanitizeUrl('https://user:pass@[::1]:8080/path'),
        );
    }

    public function testFragmentPreserved(): void
    {
        self::assertSame(
            'https://example.com/file?sig=REDACTED#section',
            UrlSanitizer::sanitizeUrl('https://example.com/file?sig=abc#section'),
        );
    }

    public function testCaseInsensitiveParamMatching(): void
    {
        self::assertSame(
            'SIG=REDACTED&page=2',
            UrlSanitizer::sanitizeQuery('SIG=abc&page=2'),
        );
    }

    public function testSecretsInExceptionUrlsAreMasked(): void
    {
        self::assertSame(
            'Failed https://example.org/?Api_Key=REDACTED&%74oken=REDACTED&secret[]=REDACTED&access_token=REDACTED&password=REDACTED&client_secret=REDACTED&page=1',
            UrlSanitizer::sanitizeText('Failed https://example.org/?Api_Key=a&%74oken=b&secret[]=c&access_token=d&password=e&client_secret=f&page=1'),
        );
    }

    public function testAtSignInQueryNotTreatedAsCredentials(): void
    {
        self::assertSame(
            'https://example.com/search?email=a@b.com',
            UrlSanitizer::sanitizeUrl('https://example.com/search?email=a@b.com'),
        );
    }

    public function testConfiguredParametersAreRedactedWhateverTheirCase(): void
    {
        UrlSanitizer::redactAlso(['api_key']);

        try {
            self::assertSame('a=1&API_Key=REDACTED&sig=REDACTED', UrlSanitizer::sanitizeQuery('a=1&API_Key=k&sig=s'));
        } finally {
            UrlSanitizer::redactAlso([]);
        }
    }
}
