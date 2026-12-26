<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Tests\DependencyInjection;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Traceway\OpenTelemetryBundle\DependencyInjection\Configuration;

final class LegacyConfigMigrationTest extends TestCase
{
    #[DataProvider('legacyKeyProvider')]
    public function testFlatKeyIsRejected(string $oldKey, string $newPath, mixed $value): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"'.$oldKey.'"');

        (new Processor())->processConfiguration(new Configuration(), [[$oldKey => $value]]);
    }

    #[DataProvider('legacyKeyProvider')]
    public function testNestedReplacementPreservesTheValue(string $oldKey, string $newPath, mixed $value): void
    {
        $input = $value;
        $keys = explode('.', $newPath);
        foreach (array_reverse($keys) as $key) {
            $input = [$key => $input];
        }

        $config = (new Processor())->processConfiguration(new Configuration(), [$input]);
        self::assertArrayNotHasKey($oldKey, $config);
        foreach ($keys as $key) {
            $config = $config[$key];
        }
        self::assertSame($value, $config);
    }

    public function testLegacyOverrideCannotReplaceNestedValueFromAnotherFile(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('"doctrine_enabled"');

        (new Processor())->processConfiguration(new Configuration(), [
            ['traces' => ['doctrine' => ['enabled' => true]]],
            ['doctrine_enabled' => false],
        ]);
    }

    /** @return \Generator<string, array{string, string, mixed}> */
    public static function legacyKeyProvider(): \Generator
    {
        yield 'traces_enabled' => ['traces_enabled', 'traces.enabled', false];
        yield 'tracer_name' => ['tracer_name', 'traces.tracer_name', 'my-app'];
        yield 'excluded_paths' => ['excluded_paths', 'traces.excluded_paths', ['/health']];
        yield 'record_client_ip' => ['record_client_ip', 'traces.record_client_ip', false];
        yield 'error_status_threshold' => ['error_status_threshold', 'traces.error_status_threshold', 503];
        yield 'console_enabled' => ['console_enabled', 'traces.console.enabled', false];
        yield 'console_excluded_commands' => ['console_excluded_commands', 'traces.console.excluded_commands', ['cache:clear']];
        yield 'http_client_enabled' => ['http_client_enabled', 'traces.http_client.enabled', false];
        yield 'http_client_excluded_hosts' => ['http_client_excluded_hosts', 'traces.http_client.excluded_hosts', ['cdn.example.com']];
        yield 'messenger_enabled' => ['messenger_enabled', 'traces.messenger.enabled', false];
        yield 'messenger_root_spans' => ['messenger_root_spans', 'traces.messenger.root_spans', true];
        yield 'doctrine_enabled' => ['doctrine_enabled', 'traces.doctrine.enabled', false];
        yield 'doctrine_record_statements' => ['doctrine_record_statements', 'traces.doctrine.record_statements', false];
        yield 'cache_enabled' => ['cache_enabled', 'traces.cache.enabled', false];
        yield 'cache_excluded_pools' => ['cache_excluded_pools', 'traces.cache.excluded_pools', ['cache.system']];
        yield 'twig_enabled' => ['twig_enabled', 'traces.twig.enabled', false];
        yield 'twig_excluded_templates' => ['twig_excluded_templates', 'traces.twig.excluded_templates', ['@WebProfiler/']];
        yield 'scheduler_enabled' => ['scheduler_enabled', 'traces.scheduler.enabled', false];
        yield 'mailer_enabled' => ['mailer_enabled', 'traces.mailer.enabled', false];
        yield 'mailer_record_subject' => ['mailer_record_subject', 'traces.mailer.record_subject', true];
        yield 'monolog_enabled' => ['monolog_enabled', 'logs.correlation.enabled', false];
        yield 'log_export_enabled' => ['log_export_enabled', 'logs.export.enabled', true];
        yield 'log_export_level' => ['log_export_level', 'logs.export.level', 'warning'];
        yield 'log_export_capture_code_attributes' => ['log_export_capture_code_attributes', 'logs.export.capture_code_attributes', true];
        yield 'log_export_unprefixed_attributes' => ['log_export_unprefixed_attributes', 'logs.export.unprefixed_attributes', false];
    }
}
