# OpenTelemetry for Symfony

A trace shows the work behind one request or message. Each timed operation
in that trace is a *span*. Start with [installation and your first trace][start],
then use this guide to decide where you need more detail.

## What Gets Traced

The bundle instruments services registered in Symfony's container. An
integration becomes available when you install its dependencies. Objects you
create directly with `new` can bypass service decoration.

| Component | Span kind | What you'll see |
| --- | --- | --- |
| HTTP requests | `SERVER` | Route template, method, status, body sizes, client and peer addresses, exceptions and subrequests |
| Console | `INTERNAL` | Command name, redacted arguments, process ID, exit code and exceptions |
| Symfony HttpClient, Guzzle and PSR-18 | `CLIENT` | Outgoing calls, response status and trace context propagation. [Client coverage][clients] depends on your service definitions. |
| Messenger | `PRODUCER`, `CONSUMER` | Dispatch and processing, transport, broker, time since dispatch, retries and batch outcomes |
| Scheduler | `CONSUMER` | Task, schedule, trigger, next run and cancellation |
| Mailer | `PRODUCER`, `CLIENT` | Message creation and transport delivery, recipient count, message ID and transport selection |
| Doctrine DBAL 3.6+ and 4.x | `CLIENT` | Queries, affected tables, transactions and connection failures. SQL text is opt-in. |
| Redis and Predis | `CLIENT` | [Command name and outcome](integrations.md#redis) when enabled |
| API Platform | Existing `SERVER` span | [Operation and resource](integrations.md#api-platform) when enabled |
| Workflow and Security | Current span | [Completed transitions](integrations.md#workflow) and [authentication events](integrations.md#security) when enabled |
| Symfony Lock | `INTERNAL` | [Lock acquisition](configuration.md#symfony-lock) time and outcome when enabled |
| Symfony Notifier | `INTERNAL` | [Notification sends](integrations.md) when enabled |
| Symfony RateLimiter | `INTERNAL` | [Limiter decisions or storage calls](integrations.md) depending on the Symfony version |
| Symfony Cache | `INTERNAL` | Reads, hits, misses, deletes, clears and tag invalidation. [PSR-6 operations][cache] are opt-in. |
| Twig | `INTERNAL` | Template names and nested renders |
| Symfony AI | `CLIENT`, `INTERNAL` | Agents, model calls, token usage, streamed results and tool calls. [Content capture][ai] is opt-in. |
| HTTP kernel | `INTERNAL` | [Kernel events and controller execution][kernel] when enabled |

With Monolog installed, the bundle adds trace context to log records. You can
also [export logs][logs] and [enable metrics][metrics] independently.

## Read a Trace

Suppose the book catalog is getting slower as you add titles. Open the
`GET /books` span and check its summary attributes before inspecting
individual queries.

| Attribute | What it tells you |
| --- | --- |
| `traceway.db.query.count` | How many statements ran |
| `traceway.db.query.duration` | Total time spent on statements, in seconds |
| `traceway.cache.hits` | How many cache reads found a value |
| `traceway.cache.misses` | How many reads missed |

If each additional book adds a query, look for repeated reads of the same
table. The totals include fast operations that fall below your configured
[duration thresholds][volume].

## Manual Instrumentation

Use `TracingInterface` for business operations that span several framework
calls. In this example the `catalog.search` span groups the work of searching
the catalog. Its name stays the same for every search term.

```php
// src/Catalog/BookSearch.php
namespace App\Catalog;

use Traceway\OpenTelemetryBundle\TracingInterface;

final class BookSearch
{
    public function __construct(
        private readonly BookRepository $books,
        private readonly TracingInterface $tracing,
    ) {
    }

    public function search(string $term): array
    {
        return $this->tracing->trace(
            'catalog.search',
            fn (): array => $this->books->findByTitle($term),
            ['catalog.search.field' => 'title'],
        );
    }
}
```

Replace `BookRepository` with your application's repository. The helper
returns the callback's result. If the callback throws, the helper records the
failure, ends the span and rethrows the exception. Nested calls to `trace()`
create child spans. The default span kind is `INTERNAL`.

In a unit test, configure your `TracingInterface` stub to invoke the callback.
Otherwise the test can skip the very code you want to exercise.

### Connect the Trace to Your UI

Use [the Symfony profiler or Twig helpers][links] to display a trace ID on
an error page. For browser instrumentation, `trace_meta()` writes the current
context to an HTML meta tag.

To propagate context in a `Server-Timing` response header instead, install
`open-telemetry/opentelemetry-propagation-server-timing` and set
`OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS=servertiming`. The SDK sends no
such header by default.

## Find Your Next Step

- Try [controller tracing and runtime switches in 4.5](4.5.md).
- Review [4.4 changes and verification](4.4.md), including the worker
  tests and the checks for deployments upgrading from 4.2.1.
- [Limit baggage, select AI operations and investigate repeated queries](diagnostics.md).
- [Choose an OTLP receiver](deployment-examples.md) or [move from Worldia](migrating-from-worldia.md).
- [Protect sensitive data](privacy.md) before turning on content capture.
- [Configure native OTLP/gRPC](grpc.md) and check delivery to a Collector.
- [Import the Grafana dashboard and configure Prometheus alerts](monitoring.md).
- **Configure the application.** See the [configuration reference][config],
  [metrics guide][metrics] and [AWS X-Ray setup][xray].
- **Investigate a problem.** Run [the doctor command][doctor], inspect a
  [single request][diagnostics] or [profile a slow request][profiling].
- **Prepare for production.** Review [deployment][deploy], [performance][perf],
  [data handling][privacy] and [semantic conventions][semconv].
- **Check the evidence.** Read the [Symfony 8.2 test report][report], the
  [4.3 verification results][results], the [PHP 8.6 results][php86] and the
  [reliability and standards results][reliability], or
  [run the checks locally][e2e].
- **Upgrade.** Follow the guides for [2.0][v2], [3.0][v3], [4.0][v4] and
  [4.3][v43]. See the [changelog][changes] for individual releases.
- **Get help.** [Report a bug][issues], [report a vulnerability privately][security]
  or [contribute a change][contribute].

[start]: ../README.md#installation
[clients]: configuration.md#outgoing-http-beyond-symfony-httpclient
[cache]: configuration.md#cache
[ai]: configuration.md#symfony-ai
[kernel]: configuration.md#kernel-tracing
[logs]: configuration.md#logs
[metrics]: metrics.md
[volume]: performance.md#keeping-span-volume-in-check
[links]: configuration.md#links-to-the-trace
[config]: configuration.md
[xray]: aws-xray.md
[doctor]: doctor.md
[diagnostics]: 4.3.md#authorized-request-diagnostics
[profiling]: profiling.md
[deploy]: ../DEPLOYMENT.md
[perf]: performance.md
[privacy]: configuration.md#what-leaves-your-application
[semconv]: semantic-conventions.md
[report]: production-test-results.md
[results]: 4.3.md#verification
[php86]: php-8.6-test-results.md
[reliability]: reliability-test-results.md
[e2e]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/README.md
[v2]: ../UPGRADE-2.0.md
[v3]: ../UPGRADE-3.0.md
[v4]: ../UPGRADE-4.0.md
[v43]: 4.3.md
[changes]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/CHANGELOG.md
[issues]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/issues
[security]: ../SECURITY.md
[contribute]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/CONTRIBUTING.md
