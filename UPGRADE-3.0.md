# Upgrading from 2.x to 3.0

Check `traces.error_status_threshold` before upgrading. If you set it below
500, Symfony will reject the configuration at startup. The other changes
primarily affect dashboard filters, alerts and saved trace searches.

## Check the HTTP Error Threshold

Remove the option to use the default of `500` or choose a value from
`500` through `599`.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        error_status_threshold: 500
```

A handled 4xx response leaves the server span's status unset. To monitor
client errors, filter on `http.response.status_code` in the 400–499 range.
This follows the [HTTP span conventions][http].

## Update Your Queries

### Attribute Names

| Before | After | Where |
| --- | --- | --- |
| `process.command` | `console.command` | Console spans |
| `process.exit_code` | `process.exit.code` | Console spans |
| `process.command.args` | `process.command_args` | Console spans |
| `email.message_id` | `messaging.message.id` | Mailer spans |
| `url.full` | `url.path`, `url.query` and `url.scheme` | HTTP server spans |

HTTP client spans still carry `url.full`. If you only need to group requests
by endpoint, use `http.route` when available.

### Database System Names

Update filters on `db.system.name` to use the registered values.

| Database | Before | After |
| --- | --- | --- |
| SQL Server | `mssql` | `microsoft.sql_server` |
| Oracle | `oracle` | `oracle.db` |
| Db2 | Driver-specific value | `ibm.db2` |
| Unknown driver | Driver-specific value | `other_sql` |

Version 3.x also emits the deprecated `db.system` with its old values,
including `mssql`, `oracle` and `db2`. Migrate to `db.system.name` while both
are available. [Version 4.0][next] removes the deprecated attributes.

### Span Names

| Operation | Before | After |
| --- | --- | --- |
| HTTP request before routing | `HTTP GET` | `GET` |
| Matched HTTP request | `HTTP GET` | `GET /api/items/{id}` |
| Outgoing HTTP request | `GET api.example.com` | `GET` |
| Messenger dispatch | `SendWelcomeEmail publish` | `send SendWelcomeEmail` |
| Messenger processing | `SendWelcomeEmail process` | `process SendWelcomeEmail` |
| Mailer message creation | `send <transport>` | `create <transport>` |

Matched requests use the router's template, including suffixes such as
`.{_format}`. An unmatched request keeps the method alone and omits
`http.route`. Messenger groups tasks by message class. Revisit dashboards
that group by a literal span name.

## Review SQL Capture

`traces.doctrine.record_statements` now defaults to `false`. With this
default, Doctrine spans omit both `db.query.text` and `db.statement`.

If you rely on SQL text, review your queries before enabling the following
option. Raw `query()` and `exec()` statements can contain personal data or
credentials.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        doctrine:
            record_statements: true
```

## Check Metrics and Alerts

- **Database latency.** Version 3.0 changes the histogram boundaries for
  `db.client.operation.duration` to 0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1,
  5 and 10 seconds. Expect a discontinuity during the rollout if you query
  individual buckets.
- **Console.** Command spans now use `INTERNAL` and carry `console.command`.
  A backend that previously hid them may start showing CLI traces.
- **Span status.** Successful Messenger, Mailer, Scheduler and cache spans
  leave the status unset. Check for `Error` when alerting on failures.
- **Messenger.** `messaging.client.sent.messages` counts transport sends.
  Synchronous handling without a transport no longer increases the counter.
- **URL redaction.** Check filters on signed URLs. The bundle masks
  `X-Amz-Signature`, `X-Amz-Credential`, `X-Amz-Security-Token`, `sig` and
  `X-Goog-Signature`.

## Install and Verify

```console
$ composer require 'traceway/opentelemetry-symfony:^3.0'
$ php bin/console cache:clear
$ php bin/console debug:config open_telemetry
```

Send a request, run a console command and dispatch a message. Confirm the
new names and check the corresponding dashboards over the deployment window.

Versions 3.x and 4.x accept the [flat keys deprecated in 2.0][old].
[Version 5.0 removes them](UPGRADE-5.0.md).

[http]: https://opentelemetry.io/docs/specs/semconv/http/http-spans/
[next]: UPGRADE-4.0.md
[old]: UPGRADE-2.0.md#flat--nested-mapping
