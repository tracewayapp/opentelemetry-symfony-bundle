# Contributing to the OpenTelemetry Symfony Bundle

If you've found a bug, [open an issue][issues] with your PHP, Symfony and
bundle versions. Include the DBAL version for database problems. Describe
what you expected, what happened and how to reproduce it. Remove credentials
and personal data from any configuration or diagnostic output.

For suspected vulnerabilities, use the [private reporting process][security].

## Set Up a Checkout

Fork the repository on GitHub. Clone your fork and install the development
dependencies. Replace `YOUR-USERNAME` with your GitHub username.

```console
$ git clone https://github.com/YOUR-USERNAME/opentelemetry-symfony-bundle.git
$ cd opentelemetry-symfony-bundle
$ composer install
$ git switch -c fix/cache-miss-tracing
```

Use a PHP version supported by the development dependencies. PHP 8.5 lets
you run the Symfony 8.2 tests. Keep runtime code compatible with PHP 8.1.

## Make and Test a Change

For a bug fix, start with a test that reproduces the failure. For a feature,
cover the new behavior and what happens when the feature is disabled.
Changes under `src/` should include the corresponding tests under `tests/`.

Run a focused test while working, then check the complete suite.

```console
$ vendor/bin/phpunit tests/Cache/TraceableCachePoolTest.php
$ vendor/bin/phpunit
$ vendor/bin/phpstan analyse --memory-limit=1G
$ vendor/bin/php-cs-fixer fix --dry-run --diff
```

To apply formatting changes, run `vendor/bin/php-cs-fixer fix` and review
the diff. The project follows the [Symfony coding standards][coding] and
checks PHPStan level 10 without a baseline.

- Start each PHP file with `declare(strict_types=1);`.
- Prefer final classes and constructor property promotion where practical.
- Avoid syntax introduced after PHP 8.1, including readonly classes and
  typed class constants.

If your change affects exported data, check the [semantic conventions][semconv]
and run the relevant [end-to-end scenario][e2e]. For persistent services,
check that the next request or message starts with clean state.

## Update the Documentation

Write for the developer using the feature. Show the smallest working
configuration, explain the default and describe how to check the result.
Follow [Symfony's documentation standards][writing] using the repository's
Markdown format. Add a note under [Unreleased][changes] for user-visible
changes. Include migration instructions if queries or configuration change.

## Submit a Pull Request

1. Review your diff and commit the change with a descriptive message.
2. Push the branch to your fork and open a pull request.
3. Explain the problem, the behavior after the change and how you tested it.
4. Check the [compatibility matrix][ci] and [end-to-end jobs][jobs].

A maintainer reviews each pull request before merge. Changes to span names,
attribute keys and metric names are reviewed against the targeted convention
release. The test suite and CI checks must pass.

Maintainers publish releases by pushing a version tag such as `v4.2.1` and
creating a GitHub release from the corresponding changelog entry.

[issues]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues
[security]: SECURITY.md
[coding]: https://symfony.com/doc/current/contributing/code/standards.html
[semconv]: docs/semantic-conventions.md
[e2e]: e2e/README.md
[writing]: https://symfony.com/doc/current/contributing/documentation/standards.html
[changes]: CHANGELOG.md#unreleased
[ci]: .github/workflows/ci.yml
[jobs]: .github/workflows/e2e.yml
