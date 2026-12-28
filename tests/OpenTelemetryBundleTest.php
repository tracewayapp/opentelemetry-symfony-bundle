<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests;

use OpenTelemetry\API\Globals;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Common\Configuration\Variables;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\CacheTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\HttpClientTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\MessengerMiddlewarePass;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;

final class OpenTelemetryBundleTest extends TestCase
{
    /** @var array<string, array{mixed, mixed, string|false}> */
    private array $environment = [];

    protected function setUp(): void
    {
        parent::setUp();

        // A boot can write to the process environment as well as both PHP arrays.
        foreach ([
            Variables::OTEL_EXPORTER_OTLP_HEADERS,
            Variables::OTEL_RESOURCE_ATTRIBUTES,
            Variables::OTEL_PHP_AUTOLOAD_ENABLED,
            Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE,
            Variables::OTEL_SERVICE_NAME,
            'OTEL_PHP_DEBUG_SCOPES_DISABLED',
            'SYMFONY_DOTENV_VARS',
        ] as $name) {
            $this->environment[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        }
    }

    public function testInstrumentationScopeSchemaUrlIsThePinnedSemconvRelease(): void
    {
        self::assertSame('https://opentelemetry.io/schemas/1.46.0', OpenTelemetryBundle::SCHEMA_URL);
    }

    #[RunInSeparateProcess]
    public function testOnlyTheDotenvRecipePlaceholderFallsBackToTheComposerRoot(): void
    {
        $key = Variables::OTEL_SERVICE_NAME;
        $_SERVER[$key] = $_ENV[$key] = '%project_name%';
        $_SERVER['SYMFONY_DOTENV_VARS'] = 'APP_ENV';

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer(new ContainerBuilder());
        $bundle->boot();
        self::assertSame('%project_name%', $_ENV[$key]);

        $_SERVER['SYMFONY_DOTENV_VARS'] = 'APP_ENV,OTEL_SERVICE_NAME';
        $bundle->boot();
        self::assertSame(OpenTelemetryBundle::PACKAGE_NAME, $_ENV[$key]);
        self::assertSame($_ENV[$key], $_SERVER[$key]);
        self::assertFalse(getenv($key));

        $_SERVER[$key] = $_ENV[$key] = 'orders';
        $bundle->boot();
        self::assertSame('orders', $_ENV[$key]);

        $_SERVER[$key] = $_ENV[$key] = '%project_name%';
        $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES] = 'service.version=1,service.name=orders';
        $bundle->boot();
        self::assertArrayNotHasKey($key, $_ENV);
        self::assertArrayNotHasKey($key, $_SERVER);
    }

    #[RunInSeparateProcess]
    public function testSdkResourceNameTakesPrecedenceOverTheRecipePlaceholder(): void
    {
        $_SERVER[Variables::OTEL_SERVICE_NAME] = $_ENV[Variables::OTEL_SERVICE_NAME] = '%project_name%';
        $_SERVER['SYMFONY_DOTENV_VARS'] = 'OTEL_SERVICE_NAME';
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => false,
            'use_putenv' => false,
            'resource_attributes' => ['service.name' => 'orders'],
            'exporter_otlp_headers' => [],
        ]);
        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        self::assertArrayNotHasKey(Variables::OTEL_SERVICE_NAME, $_ENV);
        self::assertSame('orders', Configuration::getMap(Variables::OTEL_RESOURCE_ATTRIBUTES)['service.name']);
    }

    public function testGetPathReturnsPackageRoot(): void
    {
        $bundle = new OpenTelemetryBundle();

        $expected = \dirname(__DIR__);
        self::assertSame($expected, $bundle->getPath());
    }

    public function testBuildRegistersHttpClientTracingPass(): void
    {
        $container = new ContainerBuilder();
        $bundle = new OpenTelemetryBundle();
        $bundle->build($container);

        $passes = $container->getCompilerPassConfig()->getBeforeOptimizationPasses();
        $found = false;
        foreach ($passes as $pass) {
            if ($pass instanceof HttpClientTracingPass) {
                $found = true;
                break;
            }
        }

        self::assertTrue($found, 'HttpClientTracingPass should be registered');
    }

    public function testBuildRegistersCacheTracingPass(): void
    {
        $container = new ContainerBuilder();
        $bundle = new OpenTelemetryBundle();
        $bundle->build($container);

        $passes = $container->getCompilerPassConfig()->getBeforeOptimizationPasses();
        $found = false;
        foreach ($passes as $pass) {
            if ($pass instanceof CacheTracingPass) {
                $found = true;
                break;
            }
        }

        self::assertTrue($found, 'CacheTracingPass should be registered');
    }

    public function testBuildRegistersMessengerMiddlewarePass(): void
    {
        $container = new ContainerBuilder();
        $bundle = new OpenTelemetryBundle();
        $bundle->build($container);

        $passes = $container->getCompilerPassConfig()->getBeforeOptimizationPasses();
        $found = false;
        foreach ($passes as $pass) {
            if ($pass instanceof MessengerMiddlewarePass) {
                $found = true;
                break;
            }
        }

        self::assertTrue($found, 'MessengerMiddlewarePass should be registered');
    }

    public function testBootDoesNotSetOpenTelemetryConfigWithoutConfiguration(): void
    {
        $container = new ContainerBuilder();
        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        foreach ([Variables::OTEL_EXPORTER_OTLP_HEADERS, Variables::OTEL_RESOURCE_ATTRIBUTES, Variables::OTEL_PHP_AUTOLOAD_ENABLED, Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE] as $variable) {
            self::assertArrayNotHasKey($variable, $_SERVER);
            self::assertArrayNotHasKey($variable, $_ENV);
            self::assertFalse(getenv($variable));
            self::assertFalse(Configuration::has($variable));
        }

        $reflection = new \ReflectionClass(Globals::class);

        self::assertIsArray($reflection->getStaticPropertyValue('initializers'));
        self::assertSame([], $reflection->getStaticPropertyValue('initializers'));
    }

    public function testOpenTelemetryWasNotAutoloadedIfNotConfigured(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => false,
            'use_putenv' => false,
            'resource_attributes' => [],
            'exporter_otlp_headers' => [],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        $reflection = new \ReflectionClass(Globals::class);
        self::assertSame([], $reflection->getStaticPropertyValue('initializers'));
    }

    public function testOpenTelemetryWasAutoloadedIfConfigured(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => true,
            'use_putenv' => false,
            'resource_attributes' => [],
            'exporter_otlp_headers' => [],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        $reflection = new \ReflectionClass(Globals::class);

        self::assertIsArray($reflection->getStaticPropertyValue('initializers'));
        self::assertNotSame([], $reflection->getStaticPropertyValue('initializers'));
    }

    public function testOpenTelemetryWasNotAutoloadedIfAutoloadWasAlreadyEnabledUsingServerGlobalBeforeBundleBoot(): void
    {
        $_SERVER[Variables::OTEL_PHP_AUTOLOAD_ENABLED] = 'true';

        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => true,
            'use_putenv' => false,
            'resource_attributes' => [],
            'exporter_otlp_headers' => [],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        $reflection = new \ReflectionClass(Globals::class);
        self::assertSame([], $reflection->getStaticPropertyValue('initializers'));
    }

    public function testOpenTelemetryWasNotAutoloadedIfAutoloadWasAlreadyEnabledUsingPutenvBeforeBundleBoot(): void
    {
        putenv(\sprintf('%1$s=%2$s', Variables::OTEL_PHP_AUTOLOAD_ENABLED, 'true'));

        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => true,
            'use_putenv' => false,
            'resource_attributes' => [],
            'exporter_otlp_headers' => [],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        $reflection = new \ReflectionClass(Globals::class);
        self::assertSame([], $reflection->getStaticPropertyValue('initializers'));
    }

    public function testSdkIsLoadedWhenDotenvEnabledItAfterComposerRan(): void
    {
        $_SERVER[Variables::OTEL_PHP_AUTOLOAD_ENABLED] = 'true';
        $_SERVER['SYMFONY_DOTENV_VARS'] = 'APP_ENV,'.Variables::OTEL_PHP_AUTOLOAD_ENABLED;

        foreach ([1, 2] as $boot) {
            $bundle = new OpenTelemetryBundle();
            $bundle->setContainer(new ContainerBuilder());
            $bundle->boot();
        }

        self::assertCount(1, (new \ReflectionClass(Globals::class))->getStaticPropertyValue('initializers'), 'once, however often the kernel boots');
    }

    public function testResourceAttributesAcceptAnyScalar(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => false,
            'use_putenv' => false,
            'resource_attributes' => ['service.version' => 1.2, 'canary' => true, 'build' => 42, 'unset' => null],
            'exporter_otlp_headers' => [],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        self::assertSame('service.version=1.2,canary=true,build=42', $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES]);
    }

    public function testDebugScopesDisabledWhenAssertionsAreOnOutsideDebug(): void
    {
        if ('1' !== \ini_get('zend.assertions')) {
            self::markTestSkipped('zend.assertions is not enabled in this runtime.');
        }

        $this->bootWithDebug(false);

        self::assertSame('true', $_SERVER['OTEL_PHP_DEBUG_SCOPES_DISABLED']);
    }

    public function testDebugScopesLeftAloneInDebugMode(): void
    {
        if ('1' !== \ini_get('zend.assertions')) {
            self::markTestSkipped('zend.assertions is not enabled in this runtime.');
        }

        $this->bootWithDebug(true);

        self::assertArrayNotHasKey('OTEL_PHP_DEBUG_SCOPES_DISABLED', $_SERVER);
    }

    public function testExplicitDebugScopesValueIsNotOverwritten(): void
    {
        $_SERVER['OTEL_PHP_DEBUG_SCOPES_DISABLED'] = 'false';

        $this->bootWithDebug(false);

        self::assertSame('false', $_SERVER['OTEL_PHP_DEBUG_SCOPES_DISABLED']);
    }

    public function testProcessDebugScopesSettingIsRespected(): void
    {
        putenv('OTEL_PHP_DEBUG_SCOPES_DISABLED=false');

        $this->bootWithDebug(false);

        self::assertSame('false', getenv('OTEL_PHP_DEBUG_SCOPES_DISABLED'));
        self::assertArrayNotHasKey('OTEL_PHP_DEBUG_SCOPES_DISABLED', $_SERVER);
        self::assertArrayNotHasKey('OTEL_PHP_DEBUG_SCOPES_DISABLED', $_ENV);
    }

    public function testDebugScopesDisabledWithoutSdkConfig(): void
    {
        if ('1' !== \ini_get('zend.assertions')) {
            self::markTestSkipped('zend.assertions is not enabled in this runtime.');
        }

        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', false);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        self::assertSame(
            'true',
            $_SERVER['OTEL_PHP_DEBUG_SCOPES_DISABLED'],
            'sdk.enabled defaults to false, so this must not depend on the sdk config parameter',
        );
    }

    public function testExplicitTemporalityIsAppliedAtBoot(): void
    {
        $this->bootWithTemporality('delta');

        self::assertSame('delta', $_SERVER[Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE]);
    }

    public function testAutoKeepsTheSdkDefaultUnderTheCli(): void
    {
        $this->bootWithTemporality('auto');

        self::assertArrayNotHasKey(Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE, $_SERVER, 'PHPUnit runs under the cli SAPI, a long-lived runtime');
    }

    public function testEnvironmentValueWinsOverConfiguration(): void
    {
        $_SERVER[Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE] = 'cumulative';

        $this->bootWithTemporality('delta');

        self::assertSame('cumulative', $_SERVER[Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE]);
    }

    public function testUnsetTemporalityChangesNothing(): void
    {
        $this->bootWithTemporality(null);

        self::assertArrayNotHasKey(Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE, $_SERVER);
    }

    private function bootWithTemporality(?string $temporality): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', true);
        $container->setParameter('open_telemetry.metrics.temporality', $temporality);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();
    }

    private function bootWithDebug(bool $debug): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.debug', $debug);
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => false,
            'use_putenv' => false,
            'resource_attributes' => [],
            'exporter_otlp_headers' => [],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();
    }

    public function testOpenTelemetryConfigurationWasUsedWithPutEnv(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => true,
            'use_putenv' => true,
            'resource_attributes' => ['service.version' => '1.0', 'deployment.environment' => 'dev'],
            'exporter_otlp_headers' => ['other-config-value' => 'abc', 'Authorization' => 'api-key'],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        $expectedResourceAttributes = 'service.version=1.0,deployment.environment=dev';

        self::assertSame($expectedResourceAttributes, $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES]);
        self::assertSame($expectedResourceAttributes, $_ENV[Variables::OTEL_RESOURCE_ATTRIBUTES]);
        self::assertSame($expectedResourceAttributes, getenv(Variables::OTEL_RESOURCE_ATTRIBUTES));

        self::assertSame(['service.version' => '1.0', 'deployment.environment' => 'dev'], Configuration::getMap(Variables::OTEL_RESOURCE_ATTRIBUTES));

        $expectedExporterOtlpHeaders = 'other-config-value=abc,Authorization=api-key';

        self::assertSame($expectedExporterOtlpHeaders, $_SERVER[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertSame($expectedExporterOtlpHeaders, $_ENV[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertSame($expectedExporterOtlpHeaders, getenv(Variables::OTEL_EXPORTER_OTLP_HEADERS));

        self::assertSame(['other-config-value' => 'abc', 'Authorization' => 'api-key'], Configuration::getMap(Variables::OTEL_EXPORTER_OTLP_HEADERS));
    }

    public function testOpenTelemetryConfigurationWasUsedWithoutPutEnv(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => true,
            'use_putenv' => false,
            'resource_attributes' => ['service.version' => '1.0', 'deployment.environment' => 'dev'],
            'exporter_otlp_headers' => ['other-config-value' => 'abc', 'Authorization' => 'api-key'],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        $expectedResourceAttributes = 'service.version=1.0,deployment.environment=dev';

        self::assertSame($expectedResourceAttributes, $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES]);
        self::assertSame($expectedResourceAttributes, $_ENV[Variables::OTEL_RESOURCE_ATTRIBUTES]);
        self::assertFalse(getenv(Variables::OTEL_RESOURCE_ATTRIBUTES));

        self::assertSame(['service.version' => '1.0', 'deployment.environment' => 'dev'], Configuration::getMap(Variables::OTEL_RESOURCE_ATTRIBUTES));

        $expectedExporterOtlpHeaders = 'other-config-value=abc,Authorization=api-key';

        self::assertSame($expectedExporterOtlpHeaders, $_SERVER[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertSame($expectedExporterOtlpHeaders, $_ENV[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertFalse(getenv(Variables::OTEL_EXPORTER_OTLP_HEADERS));

        self::assertSame(['other-config-value' => 'abc', 'Authorization' => 'api-key'], Configuration::getMap(Variables::OTEL_EXPORTER_OTLP_HEADERS));
    }

    public function testOpenTelemetryConfigurationWasMergedWithoutPutEnv(): void
    {
        $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES] = 'service.version=2.0,custom.name=custom.value';
        $_SERVER[Variables::OTEL_EXPORTER_OTLP_HEADERS] = 'other-config-value=foo,custom.header=custom.abc';

        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => true,
            'use_putenv' => false,
            'resource_attributes' => ['service.version' => '1.0', 'deployment.environment' => 'dev'],
            'exporter_otlp_headers' => ['other-config-value' => 'abc', 'Authorization' => 'api-key'],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        $expectedResourceAttributes = 'service.version=1.0,custom.name=custom.value,deployment.environment=dev';

        self::assertSame($expectedResourceAttributes, $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES]);
        self::assertSame($expectedResourceAttributes, $_ENV[Variables::OTEL_RESOURCE_ATTRIBUTES]);
        self::assertFalse(getenv(Variables::OTEL_RESOURCE_ATTRIBUTES));

        self::assertSame(['service.version' => '1.0', 'custom.name' => 'custom.value', 'deployment.environment' => 'dev'], Configuration::getMap(Variables::OTEL_RESOURCE_ATTRIBUTES));

        $expectedExporterOtlpHeaders = 'other-config-value=abc,custom.header=custom.abc,Authorization=api-key';

        self::assertSame($expectedExporterOtlpHeaders, $_SERVER[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertSame($expectedExporterOtlpHeaders, $_ENV[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertFalse(getenv(Variables::OTEL_EXPORTER_OTLP_HEADERS));

        self::assertSame(['other-config-value' => 'abc', 'custom.header' => 'custom.abc', 'Authorization' => 'api-key'], Configuration::getMap(Variables::OTEL_EXPORTER_OTLP_HEADERS));
    }

    public function testOpenTelemetryConfigurationWasMergedWithPutEnv(): void
    {
        putenv(\sprintf('%1$s=%2$s', Variables::OTEL_RESOURCE_ATTRIBUTES, 'service.version=2.0,custom.name=custom.value'));
        putenv(\sprintf('%1$s=%2$s', Variables::OTEL_EXPORTER_OTLP_HEADERS, 'other-config-value=foo,custom.header=custom.abc'));

        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => true,
            'use_putenv' => true,
            'resource_attributes' => ['service.version' => '1.0', 'deployment.environment' => 'dev'],
            'exporter_otlp_headers' => ['other-config-value' => 'abc', 'Authorization' => 'api-key'],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        $expectedResourceAttributes = 'service.version=1.0,custom.name=custom.value,deployment.environment=dev';

        self::assertSame($expectedResourceAttributes, $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES]);
        self::assertSame($expectedResourceAttributes, $_ENV[Variables::OTEL_RESOURCE_ATTRIBUTES]);
        self::assertSame($expectedResourceAttributes, getenv(Variables::OTEL_RESOURCE_ATTRIBUTES));

        self::assertSame(['service.version' => '1.0', 'custom.name' => 'custom.value', 'deployment.environment' => 'dev'], Configuration::getMap(Variables::OTEL_RESOURCE_ATTRIBUTES));

        $expectedExporterOtlpHeaders = 'other-config-value=abc,custom.header=custom.abc,Authorization=api-key';

        self::assertSame($expectedExporterOtlpHeaders, $_SERVER[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertSame($expectedExporterOtlpHeaders, $_ENV[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertSame($expectedExporterOtlpHeaders, getenv(Variables::OTEL_EXPORTER_OTLP_HEADERS));

        self::assertSame(['other-config-value' => 'abc', 'custom.header' => 'custom.abc', 'Authorization' => 'api-key'], Configuration::getMap(Variables::OTEL_EXPORTER_OTLP_HEADERS));
    }

    public function testAMalformedVariableIsIgnoredAsTheSdkDoesInsteadOfFailingTheBoot(): void
    {
        $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES] = 'garbage,=,x==y';
        $_SERVER[Variables::OTEL_EXPORTER_OTLP_HEADERS] = 'no-separator';

        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => false,
            'use_putenv' => false,
            'resource_attributes' => ['service.version' => '1.0'],
            'exporter_otlp_headers' => ['Authorization' => 'api-key'],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);

        $errorLog = (string) \ini_get('error_log');
        ini_set('error_log', $logFile = tempnam(sys_get_temp_dir(), 'otel_bundle_'));
        try {
            $bundle->boot();
        } finally {
            ini_set('error_log', $errorLog);
        }

        self::assertSame(['service.version' => '1.0'], Configuration::getMap(Variables::OTEL_RESOURCE_ATTRIBUTES));
        self::assertSame(['Authorization' => 'api-key'], Configuration::getMap(Variables::OTEL_EXPORTER_OTLP_HEADERS));
        self::assertStringContainsString('Ignoring OTEL_RESOURCE_ATTRIBUTES', (string) file_get_contents($logFile));
        unlink($logFile);
    }

    public function testMergeEnvVariablePercentEncodesReservedCharacters(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => false,
            'use_putenv' => false,
            'resource_attributes' => [],
            'exporter_otlp_headers' => ['Authorization' => 'Basic a,b=c'],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        // "," and "=" in the value must not corrupt the baggage-format variable.
        self::assertSame('Authorization=Basic%20a%2Cb%3Dc', $_SERVER[Variables::OTEL_EXPORTER_OTLP_HEADERS]);
        self::assertSame(
            'Basic a,b=c',
            rawurldecode(Configuration::getMap(Variables::OTEL_EXPORTER_OTLP_HEADERS)['Authorization']),
            'the OTLP exporter rawurldecodes header values, so the round-trip must be lossless',
        );
    }

    public function testConfigurationIsMergedIntoAVariableOfTheProcessEnvironment(): void
    {
        if (\PHP_ZTS) {
            self::markTestSkipped('A threaded runtime shares its environment between requests.');
        }

        putenv(Variables::OTEL_RESOURCE_ATTRIBUTES.'=k8s.pod.name=shop-1,service.version=2.0');
        putenv(Variables::OTEL_EXPORTER_OTLP_HEADERS.'=x-tenant=acme');

        $container = new ContainerBuilder();
        $container->setParameter('open_telemetry.sdk.config', [
            'enabled' => true,
            'autoload_enabled' => false,
            'use_putenv' => false,
            'resource_attributes' => ['service.version' => '1.0'],
            'exporter_otlp_headers' => ['Authorization' => 'api-key'],
        ]);

        $bundle = new OpenTelemetryBundle();
        $bundle->setContainer($container);
        $bundle->boot();

        self::assertSame(['k8s.pod.name' => 'shop-1', 'service.version' => '1.0'], Configuration::getMap(Variables::OTEL_RESOURCE_ATTRIBUTES));
        self::assertSame(['x-tenant' => 'acme', 'Authorization' => 'api-key'], Configuration::getMap(Variables::OTEL_EXPORTER_OTLP_HEADERS));
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Globals::reset();
        // Reset the bundle's once-per-process guard together with the SDK initializers.
        (new \ReflectionProperty(OpenTelemetryBundle::class, 'sdkAutoloaded'))->setValue(null, false);

        foreach ($this->environment as $name => [$server, $env, $process]) {
            unset($_SERVER[$name], $_ENV[$name]);
            if (null !== $server) {
                $_SERVER[$name] = $server;
            }
            if (null !== $env) {
                $_ENV[$name] = $env;
            }
            putenv(false === $process ? $name : $name.'='.$process);
        }
    }
}
