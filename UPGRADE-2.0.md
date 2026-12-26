# Upgrading from 1.x to 2.0

Version 2.0 groups settings by signal. Move tracing options under `traces`
and Monolog options under `logs`. The `metrics` section stays unchanged.

You can upgrade before moving the keys. Each flat key triggers a Symfony
deprecation that identifies its replacement. If your dashboards read
`monolog.context.*` or `monolog.extra.*`, review the [log attribute
change][logs] before deploying.

## Check Your Dependencies

If your application pins OpenTelemetry packages, check the following
constraints before updating the bundle.

| Package | 1.x | 2.0 |
| --- | --- | --- |
| `open-telemetry/api` | `^1.0` | `^1.9` |
| `open-telemetry/context` | `^1.0` | `^1.5` |
| `open-telemetry/sdk` | `^1.0` | `^1.14` |
| `open-telemetry/sem-conv` | `^1.0` | `^1.38` |
| `symfony/phpunit-bridge` (bundle development only) | `^6.4`, `^7.0` or `^8.0` | `^7.2` or `^8.0` |

```console
$ composer require 'traceway/opentelemetry-symfony:^2.0'
$ php bin/console cache:clear
```

Review the deprecations and check each environment's configuration files.

## Before and After

Suppose your 1.x configuration excludes health checks and uses a separate
trace for each message.

```yaml
# config/packages/open_telemetry.yaml (1.x)
open_telemetry:
    excluded_paths: ['/health']
    messenger_root_spans: true
    log_export_unprefixed_attributes: false
```

Replace those entries with the equivalent 2.0 configuration. The explicit
`false` preserves the log attributes your dashboards already use.

```yaml
# config/packages/open_telemetry.yaml (2.0)
open_telemetry:
    traces:
        excluded_paths: ['/health']
        messenger:
            root_spans: true
    logs:
        export:
            unprefixed_attributes: false
```

## Flat → Nested Mapping

All paths are relative to `open_telemetry`. Each dot in the second column
represents a level of YAML nesting.

| Legacy key (v1.x) | New nested location (v2.0) |
|---|---|
| `traces_enabled` | `traces.enabled` |
| `tracer_name` | `traces.tracer_name` |
| `excluded_paths` | `traces.excluded_paths` |
| `record_client_ip` | `traces.record_client_ip` |
| `error_status_threshold` | `traces.error_status_threshold` |
| `console_enabled` | `traces.console.enabled` |
| `console_excluded_commands` | `traces.console.excluded_commands` |
| `http_client_enabled` | `traces.http_client.enabled` |
| `http_client_excluded_hosts` | `traces.http_client.excluded_hosts` |
| `messenger_enabled` | `traces.messenger.enabled` |
| `messenger_root_spans` | `traces.messenger.root_spans` |
| `doctrine_enabled` | `traces.doctrine.enabled` |
| `doctrine_record_statements` | `traces.doctrine.record_statements` |
| `cache_enabled` | `traces.cache.enabled` |
| `cache_excluded_pools` | `traces.cache.excluded_pools` |
| `twig_enabled` | `traces.twig.enabled` |
| `twig_excluded_templates` | `traces.twig.excluded_templates` |
| `scheduler_enabled` | `traces.scheduler.enabled` |
| `mailer_enabled` | `traces.mailer.enabled` |
| `mailer_record_subject` | `traces.mailer.record_subject` |
| `monolog_enabled` | `logs.correlation.enabled` |
| `log_export_enabled` | `logs.export.enabled` |
| `log_export_level` | `logs.export.level` |
| `log_export_capture_code_attributes` | `logs.export.capture_code_attributes` |
| `log_export_unprefixed_attributes` | `logs.export.unprefixed_attributes` |

## Log Attributes

Version 2.0 changes the default for `logs.export.unprefixed_attributes` to
`true`. For example, a Monolog context field named `order_id` appears as
`order_id` in exported log attributes. Previously it appeared as
`monolog.context.order_id`. The same change applies to `monolog.extra.*`.

Update saved queries to use the flat names, or set the option to `false`
as shown above. This setting affects exported records. Monolog correlation
has its own switch.

## Conflict Detection

Defining both `doctrine_enabled` and `traces.doctrine.enabled` in one
configuration block raises `InvalidConfigurationException`, even when their
values agree. Remove the old key when you add its replacement.

Symfony processes separate configuration files before merging them. A
legacy key in an environment override can therefore change a nested setting
in the base file. Migrate both files together.

## Verify the Migration

```console
$ php bin/console debug:config open_telemetry
```

Confirm that the output uses nested keys and your exclusions still apply.
If you export logs, inspect one record and check that the attributes match
your dashboard queries.

## Timeline

Versions 2.x through 4.x accept flat keys with a deprecation notice.
[Version 5.0 removes them](UPGRADE-5.0.md). Continue with the
[3.0 upgrade guide][next] when you're ready to update the telemetry names.

[logs]: #log-attributes
[next]: UPGRADE-3.0.md
