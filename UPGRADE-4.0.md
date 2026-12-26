# Upgrading from 3.x to 4.0

Version 4.0 removes four deprecated Doctrine span attributes. Version 3.x
already emits their replacements, so you can update dashboards and alerts
before deploying the new bundle.

## Database Span Attributes

Search saved queries, dashboards and Collector processors for these names.

| Removed in 4.0 | Use instead | What changes |
| --- | --- | --- |
| `db.system` | `db.system.name` | Use the database values below. |
| `db.statement` | `db.query.text` | Available when statement capture is enabled. |
| `db.operation` | `db.operation.name` | The value stays the same. |
| `db.name` | `db.namespace` | The value stays the same. |

Update filters that use `mssql`, `oracle` or `db2` to match
`microsoft.sql_server`, `oracle.db` or `ibm.db2` respectively. For example,
a SQL Server dashboard should now filter on
`db.system.name = "microsoft.sql_server"`.

Removing duplicate attributes also avoids sending the full SQL statement
twice. See the [OpenTelemetry database migration guide][migration].

## Removed PHP API

If you call `Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbSystemResolver::legacyValue()`
directly, remove that call and use the stable database system value.
Applications that only use the bundle's instrumentation need no PHP changes.

## Install and Verify

```console
$ composer require 'traceway/opentelemetry-symfony:^4.0'
$ php bin/console cache:clear
$ php bin/console debug:config open_telemetry
```

Open a trace for a request that queries the database. Check the value of
`db.system.name` and confirm your saved queries return the new spans.

Version 4.x still accepts the [legacy flat configuration keys][keys] with a
deprecation notice. [Version 5.0 removes them](UPGRADE-5.0.md).

## Optional Volume Controls

- Set `traces.doctrine.max_spans_per_trace` to cap database spans. Further
  queries still run. The active parent reports `traceway.db.spans_dropped`.
- Use `traces.messenger.excluded_messages` to skip tracing particular message
  classes.

See [performance tuning][performance] and the [4.3 upgrade guide][next]
for additional controls introduced later in the 4.x series.

[migration]: https://opentelemetry.io/docs/specs/semconv/non-normative/db-migration/
[keys]: UPGRADE-2.0.md#flat--nested-mapping
[performance]: docs/performance.md#keeping-span-volume-in-check
[next]: docs/4.3.md
