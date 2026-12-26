# Upgrading from 4.x to 5.0

Version 5.0 removes the 25 flat configuration keys deprecated in 2.0.
Symfony now reports an unrecognized option during container compilation
if any of these keys are present. If you already use the nested options,
you can keep your configuration as it is.

## Check Your Dependencies

The bundle keeps its PHP 8.1 and Symfony 6.4 minimums. This change removes
a normalization step and uses Symfony Config's existing validation. It
requires no newer PHP syntax or framework APIs. The Symfony version you
install can require a newer PHP release.

| Symfony release | Minimum PHP version |
| --- | --- |
| [6.4](https://symfony.com/releases/6.4) | 8.1 |
| [7.4](https://symfony.com/releases/7.4) | 8.2 |
| [8.2](https://symfony.com/releases/8.2) | 8.4 |

Choose a [supported PHP release](https://www.php.net/supported-versions.php)
for production. Composer checks the requirements of your other dependencies,
including any optional integrations.

## Migrate Your Configuration on 4.x

Review the [complete mapping of all 25 keys](UPGRADE-2.0.md#flat--nested-mapping).
Check the files in `config/packages/`, environment overrides and any PHP
code that loads bundle configuration. Replace each old key in the same
file so the order of overrides stays the same.

For example, this configuration still works on 4.x and emits deprecations.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces_enabled: true
    excluded_paths: ['/health']
    messenger_enabled: false
    log_export_unprefixed_attributes: false
```

Use the following configuration on both versions.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        enabled: true
        excluded_paths: ['/health']
        messenger:
            enabled: false
    logs:
        export:
            unprefixed_attributes: false
```

Move `traces_enabled` to `traces.enabled`. The top-level `enabled` switch
controls automatic instrumentation across all signals. Keep explicit
`false` settings so a default cannot change how your application behaves.

The `legacy_messaging_system` setting remains available for dashboards
that still read the older OpenTelemetry messaging attribute.

## Upgrade and Verify

First warm the cache for each environment on 4.x. Fix any remaining
configuration deprecations. Then update the bundle and run the following
checks in your staging environment.

```console
$ composer require 'traceway/opentelemetry-symfony:^5.0'
$ php bin/console cache:clear --env=prod
$ php bin/console lint:container --env=prod
$ php bin/console traceway:debug:config --env=prod
```

If Symfony reports an unrecognized option, search all configuration
sources for the key it names. Adding the replacement alongside an old key
still fails. Remove the old entry and compile the container again.

Restart long-running workers after deployment. Confirm that excluded
requests stay out of traces and that logs still use the attribute names
your dashboards expect.

## Branch Verification

The migration tests check all 25 rejected keys, their nested replacements
and configuration overrides across files. The local runs below finished
without failures. Skips vary with the installed integrations and versions.

| PHP | Symfony FrameworkBundle | DBAL | SDK | Tests reported | Assertions | Skipped |
| --- | --- | --- | --- | ---: | ---: | ---: |
| 8.1.34 | 6.4.53 | 4.0.0 | 1.14.0 | 1,464 | 8,098 | 47 |
| 8.2.37 | 7.4.27 | 3.10.7 | 1.21.0 | 1,466 | 8,102 | 49 |
| 8.2.37 | 7.4.27 | 4.6.0 | 1.21.0 | 1,466 | 8,174 | 31 |
| 8.3.38 | 7.4.27 | 4.6.0 | 1.21.0 | 1,466 | 8,174 | 31 |
| 8.4.29 | 8.1.15 | 4.6.0 | 1.21.0 | 1,466 | 8,174 | 31 |
| 8.5.6 | 8.2.2 | 4.6.0 | 1.21.0 | 1,466 | 8,189 | 28 |
| 8.6.1 | 8.2.2 | 4.6.0 | 1.21.0 | 1,466 | 8,189 | 28 |

PHPStan level 10 and PHP CS Fixer also passed. The Messenger upgrade check
preserved trace and parent IDs when consuming a 4.2.1 message on 5.0.
