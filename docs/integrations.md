# Optional Symfony Integrations

Enable only the integrations your application uses. Each option is off by
default and requires the corresponding package or extension. The bundle
and tracing switches take precedence.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        api_platform: true
        workflow: true
        security: true
        redis:
            clients: ['app.redis']
        rate_limiter: true
        notifier: true
```

Replace `app.redis` with your service ID. Use `redis: true` to instrument all
supported Redis services. After changing the configuration, rebuild the
container and [check the registrations](#check-which-integrations-are-active).

## Redis

The bundle traces commands on configured Redis clients under an active
parent span. A `GET` creates a `CLIENT` span named `GET` with
`db.system.name=redis` and `db.operation.name=GET`. See the
[Redis semantic conventions](https://opentelemetry.io/docs/specs/semconv/db/redis/).

| Client | How to enable it |
| --- | --- |
| Predis | Register a service whose class is `Predis\Client`. The bundle instruments direct definitions and preserves the concrete type. Use a [patched Predis release](https://packagist.org/packages/predis/predis/advisories). |
| Native `Redis` or `RedisCluster` | Install `ext-redis` and `ext-opentelemetry` on PHP 8.2 or later, including the PHP runtime that warms the container. Register the client as a Symfony service. |

The Predis integration covers `executeCommand()`, dynamic commands and
`executeRaw()`. Unrecognized command names become `_OTHER`. Predis
subclasses, clients built by service factories and calls made directly to
the connection bypass this instrumentation.

The native integration installs [OpenTelemetry hooks](https://github.com/open-telemetry/opentelemetry-php-instrumentation)
for common command methods on configured clients. Services with an existing
configurator are left alone. Configure the client before its first command
because the extension cannot hook a method that has already run.
Native raw commands, methods outside the [command list](../src/Redis/RedisTelemetry.php)
and Redis clients created outside the container are outside this coverage.
Pipeline and transaction helpers can bypass individual commands or queue
them before execution. A span for a queued command measures the method call.

The bundle leaves active Redis auto-instrumentation in control to avoid
duplicate spans. If you use `mismatch/opentelemetry-auto-redis` and want
the bundle to own these calls, set
`OTEL_PHP_DISABLED_INSTRUMENTATIONS=redis` before warming the cache and
starting the PHP processes.

Keys, values, arguments, connection strings and error text are omitted.
A missing key leaves the status unset. Thrown exceptions, Predis error
responses and `RedisCluster` commands that return `false` with a server
error mark the child span as an error. Standalone `Redis` can retain an
earlier error after a successful command, so its integration relies on
exceptions. The bundle never clears a client's last error.

### Verify Redis tracing

Write a synthetic key, read it, delete it and read it again. Check the four
spans and confirm that the final cache miss has no error status.

To test a real cluster from a checkout of the bundle, install the development
dependencies with Composer and run the following command with Docker and
`curl` available.

```console
$ e2e/redis-cluster/run.sh
```

The [test][cluster-test] builds the native PHP
extensions from checksum-verified PECL archives and starts three Redis
primaries on an isolated loopback network. It checks commands on each
primary, a server error followed by a cache miss, a thrown exception and
the attributes and parent of every client span. It publishes no ports and
removes the cluster and temporary builds on exit.

## API Platform

With `api-platform/metadata` installed, the bundle reads the resolved
`_api_operation` on the main response and adds metadata to the request span.
It preserves the HTTP span name and route template.

| Attribute | Example |
| --- | --- |
| `traceway.api_platform.operation` | `list_orders`, or the operation class name such as `GetCollection` for generated route-like names |
| `traceway.api_platform.resource` | `Order` |
| `traceway.api_platform.collection` | `true` |

A request without an operation object is ignored. The integration reads no
URI variables, filters, request body or serialized response.

## Workflow

With `symfony/workflow` installed, each [completed transition](https://symfony.com/doc/current/workflow.html#using-events)
adds one `traceway.workflow.completed` event to the current recording
span. The event includes `traceway.workflow.name` and
`traceway.workflow.transition`. Keep names static in application
configuration. The bundle skips names that look like paths or email
addresses and omits the subject, marking and context.

If your workflow filters dispatched events, include `workflow.completed`.
A transition blocked by a guard never reaches that event.

## Security

With `symfony/security-http` installed, the bundle listens to
[Symfony Security events](https://symfony.com/doc/current/security.html#security-events)
on the application dispatcher. The current recording span receives
`traceway.security.login.success`, `traceway.security.login.failure`,
`traceway.security.logout` or `traceway.security.switch_user`. These events
carry no attributes. They leave the span status and authentication result
unchanged.

Recording a user identifier is a separate option, `traces.record_user_id`.
Check [privacy settings](privacy.md) for other sources of user data.

## Rate Limiter

Rate limiter and notifier calls create internal child spans. Calls outside
a trace, calls under a dropped local parent with the default sampler, and
idle work directly under a long-running worker command produce no spans.

Configure [Symfony Rate Limiter](https://symfony.com/doc/current/rate_limiter.html)
with `symfony/rate-limiter`. On Symfony 7.3 and later, inject the named
`RateLimiterFactoryInterface` for your limiter. For example, if you
configured a limiter called `orders`, use it in a service like this.

```php
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final class OrderQuota
{
    public function __construct(
        #[Target('orders')]
        private readonly RateLimiterFactoryInterface $factory,
    ) {
    }

    public function allow(string $key): bool
    {
        return $this->factory->create($key)->consume()->isAccepted();
    }
}
```

| Span | What to look for |
| --- | --- |
| `rate_limiter.consume` | `traceway.rate_limiter.tokens` and `traceway.rate_limiter.accepted` |
| `rate_limiter.reserve` | The number of tokens requested. Time spent waiting on the returned reservation is outside this span. |
| `rate_limiter.reset` | Time spent clearing the limiter state |

A rejected request has `traceway.rate_limiter.accepted: false`. The
decision leaves the span status unset. Symfony's `#[RateLimit]` controller
attribute uses the same instrumentation where available and still produces
HTTP 429 when the limit is exceeded.

On Symfony 6.4 through 7.2, the framework injects a final factory class.
The bundle traces its storage calls as `rate_limiter.storage.fetch`,
`rate_limiter.storage.save` and `rate_limiter.storage.delete`. These spans
measure storage latency. A single decision can involve several calls, and
the storage API does not expose the decision.

Direct references to the concrete `limiter.orders` service, factories
created in application code and the dynamic `RateLimiterBuilder` bypass
the named factory decorators. Limiter keys, client addresses and storage
IDs stay out of these spans.

## Notifier

Configure [Symfony Notifier](https://symfony.com/doc/current/notifier.html)
with `symfony/notifier`. Inject `NotifierInterface` as usual. Each call to
`send()` creates a `notifier.send` span with
`traceway.notifier.recipient_count`, the number of recipients passed to
the method. A value of zero means the caller supplied no recipients.

The span ends when `send()` returns. With asynchronous delivery, follow
the Messenger trace to see what happened after dispatch. The native
`notifier` service and Symfony's admin recipient provider remain available
unchanged. Calls made directly to that native service bypass the interface
decorator.

The span omits names, addresses, subjects, notification content and
transport settings. If either integration throws, its span carries
`error.type` and an error status. The caller receives the original
exception. Other logging and tracing integrations can record exception
text, so review your [privacy settings](privacy.md).

## Check Which Integrations Are Active

Rebuild the container and inspect the registrations in the same environment
as the application.

```console
$ php bin/console cache:clear
$ php bin/console traceway:debug:instrumentation --format=json
```

In `details`, look for `traces.api_platform`, `traces.workflow`,
`traces.security`, `traces.redis.predis`, `traces.redis.native`,
`traces.rate_limiter`, `traces.rate_limiter.storage` and `traces.notifier`.
These are registration counts. A zero can
mean the integration is disabled or Symfony has no matching service.
For a working limiter, expect either a named factory or a storage wrapper,
depending on the installed Symfony components.

[cluster-test]: https://github.com/tracewayapp/opentelemetry-symfony-bundle/blob/master/e2e/redis-cluster/RedisClusterTest.php
