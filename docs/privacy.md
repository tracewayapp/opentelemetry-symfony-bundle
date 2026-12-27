# Protecting Sensitive Data

Start with the default settings. They keep request and response headers,
SQL statements and AI conversations out of spans. Review what your
application writes to exceptions and logs before enabling export. Even a
short error message can include a customer's email address.

## Masking Fields

Use `privacy.redacted_fields` to add names to the built-in credential
list. The bundle compares names case-insensitively and replaces matching
values with `REDACTED`. The following configuration masks a custom
identifier and prevents SQL and exception text from leaving the application
through the bundle's instrumentation.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    privacy:
        redacted_fields:
            - X-Customer-ID
            - email
            - exception.message
            - db.query.text
            - messaging.message.id
```

| Where the value appears | Which name to use |
| --- | --- |
| An explicitly captured HTTP header | Its name, such as `X-Customer-ID`, or a full attribute such as `http.request.header.x-customer-id` |
| A URL query parameter | Its decoded name, such as `email`. For a URL-only rule, use `traces.redacted_query_parameters`. |
| Monolog context and extra data | A field name, including a nested key, or the exported top-level key such as `monolog.context.email` |
| An entire application log message | `log.body` |
| Exception details | `exception.message` masks the message, status description and stack trace. Use `exception.stacktrace` to hide only the stack trace. |
| Doctrine SQL and diagnostic query events | `db.query.text` |
| Messenger metadata | `messaging.message.id`, `messaging.client.id` or `rabbitmq.destination.routing_key` |

The built-in list includes authorization headers, cookies, passwords,
API keys, access tokens and common signed URL credentials. The bundle
also removes URL user information and sanitizes recognized URLs in
exception and log text. Adding names preserves these protections.

The Monolog handler masks named placeholders before interpolation and
leaves the record available to other handlers unchanged. Put private
values in the context and use a placeholder such as `{email}`. An email
address already embedded in a message is free text. Mask the whole log
body or remove the value at its source. Other handlers, custom telemetry
and third-party instrumentation need their own controls.

For SQL, prefer `traces.doctrine.record_statements: sanitized` if query text
is necessary. Literal masking is best effort. A field rule for
`db.query.text` hides the entire statement, including during diagnostics.
Table names and operation summaries can still appear.

## Limiting AI Content

Leave `traces.ai.record_content` and `diagnostics.capture_ai_content` off
unless you need the underlying conversation. When you enable either,
exclude sensitive operations and content explicitly.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        ai:
            record_content: true
            max_content_length: 1024
            excluded_routes: [account_recovery]
            excluded_commands: ['app:reconcile-payments']
            excluded_messages: ['App\Message\ReviewPayment']
            excluded_content:
                - system_instructions
                - tool_arguments
                - tool_results
                - reasoning
```

You can match exact names or use `*` in [inclusion and exclusion
patterns](diagnostics.md#capture-ai-content-for-selected-operations).
Exclusions take precedence. With route exclusions
configured, capture waits until the router has identified the route.
Messenger exclusions accept message classes and interfaces on every bus.
These rules also apply during authorized diagnostics and when Messenger
tracing is disabled. A queued message runs in a separate context, so add
the message class even if you already excluded the route that dispatched it.

The six content groups are `system_instructions`, `input_messages`,
`output_messages`, `tool_arguments`, `tool_results` and `reasoning`.
Tool exclusions cover dedicated tool spans and calls in the conversation.
A model can repeat an input in its answer. Exclude both message groups
when needed. A byte limit controls size and cannot guarantee privacy.

## Baggage

Choose [allowed keys and destinations](diagnostics.md#propagation-and-privacy)
before sharing baggage. Anyone who can send a request can provide these
values. Keep credentials, personal information and authorization decisions
out of baggage. Review redirects as well as the initial destination.

## Checking Your Configuration

Send a synthetic value through a staging request, an exception and a log
context. Inspect the resulting spans and logs, including the status
description and stack trace. Verify that the value is absent and that
non-sensitive attributes are still available. Repeat with an authorized
diagnostic request and a subsequent ordinary request in the same worker.

See [Logs and Exceptions](semantic-conventions.md#logs-and-exceptions)
before migrating exception events to the OpenTelemetry logs signal.
