# Choosing What to Propagate and Diagnose

You can pass small values to another service, limit AI content capture
to selected operations and identify repeated or slow database queries.
Configure each feature independently. The examples below belong in
`config/packages/open_telemetry.yaml`.

## Share a Value with a Downstream Service

Suppose the catalog service needs to know which version of a search
experiment is running. Set an explicit list of permitted [OpenTelemetry
baggage keys][otel] and the hosts that may receive them.

```yaml
open_telemetry:
    traces:
        baggage:
            enabled: true
            allowed_keys: ['search.variant', 'region']
            max_entries: 16
            max_value_bytes: 256
            max_bytes: 2048
        http_client:
            propagate_to: ['catalog.internal']
```

Inject `BaggageInterface` and use `with()` to set values for a single call.
The method returns the callback's result and restores the previous context
even if the callback throws.

```php
// src/Catalog/Search.php
namespace App\Catalog;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Traceway\OpenTelemetryBundle\BaggageInterface;

final class Search
{
    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly BaggageInterface $baggage,
    ) {
    }

    public function results(string $query): array
    {
        return $this->baggage->with(['search.variant' => 'compact'], fn () =>
            $this->client->request('GET', 'https://catalog.internal/search', [
                'query' => ['q' => $query],
            ])->toArray()
        );
    }
}
```

On the receiving service, enable the same keys and call
`$baggage->get('search.variant')`. A missing value returns `null`.
`all()` returns the permitted key-value pairs. Pass `null` for a key
in a nested `with()` call to remove it temporarily. Finish lazy work
inside the callback if it needs those values.

The service is available even when `traces.baggage` is disabled. In that
case `with()` simply calls your callback, `all()` returns an empty array
and the SDK keeps its usual propagation behavior. To **block all baggage**
at instrumented boundaries, enable the policy with `allowed_keys: []`.

### Propagation and Privacy

Use an SDK propagator that supports [W3C baggage][w3c], for example
`OTEL_PROPAGATORS=tracecontext,baggage`. The policy applies to instrumented
HTTP requests, Symfony HttpClient, PSR-18, Guzzle and Messenger. Tracing
must be active for automatic propagation.

* With the policy enabled, HTTP baggage requires an explicit
  `traces.http_client.propagate_to` host. An empty host list still permits
  trace headers. Keep redirects within trusted hosts or disable automatic
  redirects when a client may forward headers to another host.
* Messenger carries the permitted values in the trace context stamp.
  Limit access to transports and avoid putting secrets in messages.
  An explicit batch flush has no single message's baggage.
* Keys are case-sensitive and start with a letter. Use up to 64 ASCII
  letters, digits, dots, underscores or hyphens. Values must be UTF-8 strings
  without control characters. The policy drops credential keys,
  [redacted fields](privacy.md), baggage metadata and oversized entries.
* The limits shown above are the defaults. The policy selects keys in
  configuration order and counts percent-encoded bytes in the outgoing
  header. It discards an oversized incoming baggage header as a whole
  while continuing to read the trace headers. You can configure at most
  64 keys and 8,192 bytes.

Treat incoming values as untrusted. Never use them to authorize requests
or carry personal data. The bundle does not add them as span attributes.
Code that reads raw headers, uses its own SDK propagator or bypasses the
instrumented clients remains responsible for filtering its own data.

## Capture AI Content for Selected Operations

To inspect the prompts and answers of a support feature, scope capture to
its route names, console commands or message classes. The default remains
metadata-only. Enabling content capture can expose user input and model
output. Review [the privacy settings](privacy.md) first.

```yaml
open_telemetry:
    traces:
        ai:
            record_content: true
            included_routes: ['support_*']
            included_commands: ['app:support:preview']
            included_messages: ['App\Message\SuggestReply']
            excluded_routes: ['support_private_*']
            excluded_content: ['tool_arguments', 'tool_results', 'reasoning']
            max_content_length: 1024
```

Once any inclusion list has entries, capture requires a matching
operation. An empty list for another operation type gives that type no
permission. Without any inclusions, the existing capture settings apply.
Inclusion lists alone never turn on capture.

Use exact names or `*` to match zero or more characters. Patterns match
the whole name and are case-sensitive. For messages, an exact class or
interface also matches objects implementing or extending it. Wildcards
match the concrete class name. Patterns are limited to 255 bytes. The
configuration rejects whitespace, consecutive stars, `?` and brackets.

**Exclusions take precedence**, including for authorized one-off
diagnostics. An excluded main request blocks its fragments, and an
excluded command or message blocks nested message handling. Otherwise,
the active message takes priority over a route or command, and the
current route takes priority over a command. For example, allowing
`messenger:consume` never gives every message permission to capture
content. A deferred model response follows the decision made when
the model was invoked.

## Identify Repeated and Slow Queries

If the number of queries grows with each item on a list page, enable
Doctrine diagnostics. The following settings show the defaults once
diagnostics are enabled.

```yaml
open_telemetry:
    traces:
        doctrine:
            record_statements: false
            diagnostics:
                enabled: true
                repeat_threshold: 5
                slow_query_ms: 100
                max_patterns: 64
                max_events: 16
```

Inspect the recording main span for the request, command or message.
Diagnostics cover executed statements even when `min_duration_ms` or
`max_spans_per_trace` suppress individual database spans.

| Attribute | What it tells you |
| --- | --- |
| `traceway.db.query.repeated_patterns` | How many query patterns reached the repetition threshold |
| `traceway.db.query.max_repeat_count` | Highest count among patterns that reached the threshold |
| `traceway.db.query.n_plus_one_candidates` | How many repeated patterns begin with `SELECT` |
| `traceway.db.query.slow_count` | How many executions reached the slow-query threshold |
| `traceway.db.query.untracked` | Executions skipped by pattern tracking, including statements over 8 KiB |
| `traceway.db.query.events_dropped` | Diagnostic events omitted after the event limit |

For example, loading 20 books and fetching each author separately can
produce one `traceway.db.query.repeated` event on the fifth author lookup
and a final `max_repeat_count` of 20. Follow the local
`traceway.db.query.pattern` number to matching child spans. Check whether
the page could load those authors together. Repetition is a clue, and
intentional polling can produce the same pattern.

Each slow execution can add a `traceway.db.query.slow` event with
`traceway.db.query.duration` in seconds. Both event types share the
`max_events` budget. Set it to `0` to keep counts alone. Once the pattern
limit is reached, known patterns still accumulate counts. Slow-query
counting continues even for statements that cannot be grouped.

The bundle masks SQL literals and removes comments before comparing
patterns. It retains a bounded set of fingerprints for the current main
span and exports only local pattern numbers, operation categories, counts
and timings. No statement text or parameter values are needed. The
separate `record_statements` option still controls SQL text on database
spans. Leave it off if statements can contain sensitive information.

[otel]: https://opentelemetry.io/docs/concepts/signals/baggage/
[w3c]: https://www.w3.org/TR/baggage/
