# Security Policy

Report suspected vulnerabilities through the [private GitHub advisory
form][report]. Please keep the details out of public issues, discussions
and pull requests.

## Supported Versions

The **4.x** release line receives security fixes. Versions earlier than
4.0 are no longer supported.

## Reporting a Vulnerability

Include the following information in your private report.

- The bundle, PHP and Symfony versions you're using.
- A description of the problem and its potential impact.
- Steps to reproduce the issue, if available.

Use synthetic data in examples. Replace credentials, personal information
and private endpoints before sharing configuration or telemetry.

## What to Expect

| Step | Commitment |
| --- | --- |
| Acknowledgment | Within 3 business days and in all cases within 14 days |
| Assessment | Severity and affected versions identified within 14 days of the report |
| Fix or mitigation | A patch release of the supported line within 60 days of the report for confirmed vulnerabilities of medium or higher severity |
| Disclosure | The maintainers keep the report private until a fix is released and coordinate the disclosure date with you. |
| Credit | The release notes and GitHub advisory credit you unless you request otherwise. |

## Scope

This policy covers the bundle's code, its defaults and how it handles data
sent to telemetry systems. Examples include credentials in `url.full`, SQL
text and captured request headers.

Report vulnerabilities in third-party dependencies to their maintainers.
The bundle maintainers will update affected dependencies promptly.

Application configuration falls outside this policy. For example, enabling
raw SQL capture can expose literals in queries. Review [what leaves your
application][privacy] before enabling sensitive options. If the bundle
exposes data despite the documented safeguards, please report it privately.

[report]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/security/advisories/new
[privacy]: docs/configuration.md#what-leaves-your-application
