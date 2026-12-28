<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle;

use Composer\InstalledVersions;
use OpenTelemetry\API\Behavior\LogsMessagesTrait;
use OpenTelemetry\SDK\Common\Configuration\Configuration;
use OpenTelemetry\SDK\Common\Configuration\Variables;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\EventDispatcher\DependencyInjection\CompileListenersPass;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\AiInstrumentationPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\CacheTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\GuzzleClientTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\HttpClientMetricsPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\HttpClientTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\InstrumentationReportPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\KernelTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\LockTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\MessengerMiddlewarePass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\Psr18ClientTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\RateLimiterTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\RedisTracingPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\SpanCustomizationPass;
use Traceway\OpenTelemetryBundle\DependencyInjection\Compiler\UserIdPass;
use Traceway\OpenTelemetryBundle\Exporter\OutageAwareTransportFactory;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\Metrics\TemporalityResolver;
use Traceway\OpenTelemetryBundle\Util\Redaction;
use Traceway\OpenTelemetryBundle\Util\UrlSanitizer;

final class OpenTelemetryBundle extends Bundle
{
    use LogsMessagesTrait;

    /**
     * Composer package name. Used to look up the installed version at runtime
     * for the OTel instrumentation scope's version field (a SHOULD-level
     * recommendation in the OTel spec).
     */
    public const PACKAGE_NAME = 'traceway/opentelemetry-symfony';

    /**
     * Telemetry Schema URL the bundle's emitted signals conform to. Stamped
     * on every Tracer/Meter/Logger instrumentation scope alongside the
     * library name and version.
     *
     * @see https://opentelemetry.io/docs/specs/otel/common/instrumentation-scope/
     */
    public const SCHEMA_URL = 'https://opentelemetry.io/schemas/1.46.0';

    /** Not exposed by the SDK's Variables class; read by OpenTelemetry\Context\Context to skip DebugScope. */
    private const OTEL_PHP_DEBUG_SCOPES_DISABLED = 'OTEL_PHP_DEBUG_SCOPES_DISABLED';

    private static bool $sdkAutoloaded = false;

    private static ?string $version = null;

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }

    /**
     * Returns the installed bundle version for the instrumentation scope.
     * Resolved at runtime via Composer's runtime API (cached in
     * `vendor/composer/installed.php`, no file I/O per call). Falls back to
     * the literal string "unknown" when the package isn't Composer-installed
     * (unusual — happens in some bundled phar / single-file deploy setups).
     */
    public static function version(): string
    {
        // getPrettyVersion() throws (not null) when the package isn't Composer-installed.
        try {
            return self::$version ??= InstalledVersions::getPrettyVersion(self::PACKAGE_NAME) ?? 'unknown';
        } catch (\OutOfBoundsException) {
            return self::$version = 'unknown';
        }
    }

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new HttpClientTracingPass());
        $container->addCompilerPass(new Psr18ClientTracingPass());
        $container->addCompilerPass(new GuzzleClientTracingPass());
        $container->addCompilerPass(new HttpClientMetricsPass());
        $container->addCompilerPass(new CacheTracingPass());
        if (class_exists(CompileListenersPass::class)) {
            $container->addCompilerPass(new KernelTracingPass());
        }
        $container->addCompilerPass(new LockTracingPass());
        $container->addCompilerPass(new RateLimiterTracingPass());
        $container->addCompilerPass(new RedisTracingPass());
        $container->addCompilerPass(new MessengerMiddlewarePass(), priority: 10);
        $container->addCompilerPass(new UserIdPass());
        $container->addCompilerPass(new AiInstrumentationPass());
        $container->addCompilerPass(new SpanCustomizationPass(), PassConfig::TYPE_BEFORE_REMOVING);
        $container->addCompilerPass(new InstrumentationReportPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    public function boot(): void
    {
        parent::boot();

        if ($this->container?->hasParameter('open_telemetry.enabled') && false === $this->container->getParameter('open_telemetry.enabled')) {
            return;
        }

        // Independent of sdk.enabled: the DebugScope cost applies to any app whose spans get activated.
        $this->disableDebugScopes($this->usePutEnv());
        $meter = $this->container?->hasParameter('open_telemetry.health_meter') ? $this->container->getParameter('open_telemetry.health_meter') : null;
        Health::configure(\is_string($meter) ? $meter : null);
        if (\is_string($meter)) {
            OutageAwareTransportFactory::register(\PHP_INT_MAX, 0, '');
        }
        $this->resolveFlexServiceName();
        $this->bootSdkConfig();
        $this->autoloadSdkEnabledInDotenv();
        $this->applyMetricsTemporality($this->usePutEnv());
        $this->bootTracerProvider();
        $this->applyProcessWideOptions();
    }

    /** Older community recipes put the literal %project_name% in .env. Never change a process variable. */
    private function resolveFlexServiceName(): void
    {
        $key = Variables::OTEL_SERVICE_NAME;
        if ('%project_name%' !== ($_SERVER[$key] ?? $_ENV[$key] ?? null) || false !== getenv($key)) {
            return;
        }

        $dotenv = $_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? '';
        if (!\is_string($dotenv) || !\in_array($key, explode(',', $dotenv), true)) {
            return;
        }

        unset($_SERVER[$key], $_ENV[$key]);
        // Give a configured service.name resource priority over the package name.
        /** @var array{resource_attributes: array<string, scalar|null>}|null $sdk */
        $sdk = $this->container?->hasParameter('open_telemetry.sdk.config') ? $this->container->getParameter('open_telemetry.sdk.config') : null;
        $resources = getenv(Variables::OTEL_RESOURCE_ATTRIBUTES);
        if (false === $resources) {
            $resources = $_SERVER[Variables::OTEL_RESOURCE_ATTRIBUTES] ?? $_ENV[Variables::OTEL_RESOURCE_ATTRIBUTES] ?? '';
        }
        if (isset($sdk['resource_attributes']['service.name']) || (\is_string($resources) && preg_match('/(?:^|,)\s*service\.name\s*=/', $resources))) {
            return;
        }

        $package = InstalledVersions::getRootPackage()['name'];
        if ('__root__' !== $package && 'symfony/skeleton' !== $package) {
            $_SERVER[$key] = $_ENV[$key] = $package;
        }
    }

    /** Built here and not by its first event: with traces.kernel the dispatcher resolves the SDK before any listener runs. */
    private function bootTracerProvider(): void
    {
        foreach (['open_telemetry.xray.bootstrapper', 'open_telemetry.sdk.bootstrapper'] as $id) {
            if (null !== $this->container && $this->container->has($id)) {
                $this->container->get($id);
            }
        }
    }

    private function applyProcessWideOptions(): void
    {
        /** @var list<string> $fields */
        $fields = $this->container?->hasParameter('open_telemetry.privacy.redacted_fields') ? $this->container->getParameter('open_telemetry.privacy.redacted_fields') : [];
        Redaction::configure($fields);
        SampledOut::expectOwnSampler(true === $this->container?->hasParameter('open_telemetry.traces.own_sampler'));

        if (null !== $this->container && $this->container->hasParameter('open_telemetry.traces.redacted_query_parameters')) {
            /** @var list<string> $names */
            $names = $this->container->getParameter('open_telemetry.traces.redacted_query_parameters');
            UrlSanitizer::redactAlso($names);
        }
    }

    /** Composer's autoloader checks the flag before Symfony reads .env, so a flag set there has had no effect yet. */
    private function autoloadSdkEnabledInDotenv(): void
    {
        $fromDotenv = $_SERVER['SYMFONY_DOTENV_VARS'] ?? $_ENV['SYMFONY_DOTENV_VARS'] ?? '';
        if (self::$sdkAutoloaded
            || !\is_string($fromDotenv)
            || !\in_array(Variables::OTEL_PHP_AUTOLOAD_ENABLED, explode(',', $fromDotenv), true)
            || !Configuration::getBoolean(Variables::OTEL_PHP_AUTOLOAD_ENABLED)
            || self::isSdkEnabledWithoutDotenv()
        ) {
            return;
        }

        self::requireSdkAutoload();
    }

    /** open-telemetry/sdk-configuration reads .env by itself, and then the SDK is loaded already. */
    private static function isSdkEnabledWithoutDotenv(): bool
    {
        [$server, $env] = [$_SERVER, $_ENV];
        unset($_SERVER[Variables::OTEL_PHP_AUTOLOAD_ENABLED], $_ENV[Variables::OTEL_PHP_AUTOLOAD_ENABLED]);

        try {
            return Configuration::getBoolean(Variables::OTEL_PHP_AUTOLOAD_ENABLED);
        } finally {
            [$_SERVER, $_ENV] = [$server, $env];
        }
    }

    /**
     * The SDK reads the preference when it first builds the meter provider, which
     * is lazy, so setting it at boot works whether the bundle or OTEL_PHP_AUTOLOAD_ENABLED
     * started the SDK. An explicit environment value always wins.
     */
    private function applyMetricsTemporality(bool $usePutEnv): void
    {
        if (null === $this->container || !$this->container->hasParameter('open_telemetry.metrics.temporality')) {
            return;
        }

        $configured = $this->container->getParameter('open_telemetry.metrics.temporality');
        if (!\is_string($configured) || Configuration::has(Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE)) {
            return;
        }

        $value = TemporalityResolver::resolve($configured, \PHP_SAPI, isset($_SERVER['FRANKENPHP_WORKER']));
        if (null !== $value) {
            $this->setEnvVariable(Variables::OTEL_EXPORTER_OTLP_METRICS_TEMPORALITY_PREFERENCE, $value, $usePutEnv);
        }
    }

    private function autoloadSdk(bool $autoloadEnabled, bool $usePutEnv): void
    {
        // The flag set below is gone from $_SERVER when a worker runtime boots the kernel for its next request.
        if (!$autoloadEnabled || self::$sdkAutoloaded || Configuration::getBoolean(Variables::OTEL_PHP_AUTOLOAD_ENABLED)) {
            return;
        }

        $this->setEnvVariable(Variables::OTEL_PHP_AUTOLOAD_ENABLED, 'true', $usePutEnv);

        self::requireSdkAutoload();
    }

    private static function requireSdkAutoload(): void
    {
        self::$sdkAutoloaded = true;
        // require, not require_once: first include was a no-op because the env var was unset.
        require \sprintf('%1$s/_autoload.php', InstalledVersions::getInstallPath('open-telemetry/sdk'));
    }

    private function bootSdkConfig(): void
    {
        if (null === $this->container || !$this->container->hasParameter('open_telemetry.sdk.config')) {
            return;
        }

        /** @var array{enabled: bool, autoload_enabled: bool, use_putenv: bool, resource_attributes: array<string, scalar|null>, exporter_otlp_headers: array<string, scalar|null>, outage_protection?: array{enabled: bool, max_retries: int, cooldown: int}} $sdkConfig */
        $sdkConfig = $this->container->getParameter('open_telemetry.sdk.config');
        $usePutEnv = $sdkConfig['use_putenv'];
        $cacheDir = $this->container->hasParameter('kernel.cache_dir') ? $this->container->getParameter('kernel.cache_dir') : null;

        $this->autoloadSdk($sdkConfig['autoload_enabled'], $usePutEnv);

        $this->mergeEnvVariable(Variables::OTEL_RESOURCE_ATTRIBUTES, $sdkConfig['resource_attributes'], $usePutEnv);
        $this->mergeEnvVariable(Variables::OTEL_EXPORTER_OTLP_HEADERS, $sdkConfig['exporter_otlp_headers'], $usePutEnv);

        $outageProtection = $sdkConfig['outage_protection'] ?? null;
        if (null !== $outageProtection && $outageProtection['enabled']) {
            OutageAwareTransportFactory::register($outageProtection['max_retries'], $outageProtection['cooldown'], \is_string($cacheDir) ? $cacheDir : '');
        }
    }

    private function usePutEnv(): bool
    {
        if (null === $this->container || !$this->container->hasParameter('open_telemetry.sdk.config')) {
            return false;
        }

        /** @var array{use_putenv: bool} $sdkConfig */
        $sdkConfig = $this->container->getParameter('open_telemetry.sdk.config');

        return $sdkConfig['use_putenv'];
    }

    // With zend.assertions=1, every Context::activate() builds a DebugScope, which captures a debug_backtrace().
    private function disableDebugScopes(bool $usePutEnv): void
    {
        if ('1' !== \ini_get('zend.assertions')) {
            return;
        }

        if (null !== $this->container && $this->container->hasParameter('kernel.debug') && true === $this->container->getParameter('kernel.debug')) {
            return;
        }

        if (isset($_SERVER[self::OTEL_PHP_DEBUG_SCOPES_DISABLED]) || false !== getenv(self::OTEL_PHP_DEBUG_SCOPES_DISABLED)) {
            return;
        }

        $this->setEnvVariable(self::OTEL_PHP_DEBUG_SCOPES_DISABLED, 'true', $usePutEnv);
    }

    /**
     * @param array<string, scalar|null> $values
     */
    private function mergeEnvVariable(string $name, array $values, bool $usePutEnv): void
    {
        if ([] === $values) {
            return;
        }

        // An unset %env(default::VAR)% resolves to null.
        $values = array_map(
            static fn (mixed $value): string => \is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
            array_filter($values, static fn (mixed $value): bool => null !== $value),
        );
        if ([] === $values) {
            return;
        }

        try {
            /** @var array<string, string> $existing */
            $existing = Configuration::has($name) ? Configuration::getMap($name) : [];
        } catch (\Throwable $e) {
            // The SDK ignores a value it cannot parse; failing here instead would fail every request.
            self::logWarning(\sprintf('Ignoring %s: %s', $name, $e->getMessage()));
            $existing = [];
        }
        $combined = array_replace(array_map(rawurldecode(...), $existing), $values);

        $new = [];
        foreach ($combined as $key => $value) {
            // Percent-encode so values containing "," or "=" survive the W3C baggage format.
            $new[] = \sprintf('%1$s=%2$s', $key, rawurlencode($value));
        }

        // The SDK reads getenv() before $_SERVER, so a variable of the process environment hides the merged value.
        $isHidden = !$usePutEnv && false !== getenv($name);
        if ($isHidden && \PHP_ZTS) {
            self::logWarning(\sprintf('%1$s is set in the process environment, which hides the values configured under "open_telemetry.sdk". Add them to that variable or set "sdk.use_putenv" to true.', $name));
        }

        $this->setEnvVariable($name, implode(',', $new), $usePutEnv || ($isHidden && !\PHP_ZTS));
    }

    private function setEnvVariable(string $name, string $value, bool $usePutEnv): void
    {
        $_SERVER[$name] = $_ENV[$name] = $value;

        if ($usePutEnv) {
            putenv(\sprintf('%1$s=%2$s', $name, $value));
        }
    }
}
