# Tracing Rate Limits and Notifications

Use these integrations to see whether a request was rate limited and how
long Symfony spent sending a notification. Both integrations are off by
default. Enable the ones you use after configuring the corresponding
Symfony services.

```yaml
# config/packages/open_telemetry.yaml
open_telemetry:
    traces:
        rate_limiter: true
        notifier: true
```

Each integration creates internal child spans under the current operation.
Calls outside a trace, calls under a dropped local parent with the default
sampler, and idle work directly under a long-running worker command do
not produce spans. The bundle and tracing switches take precedence.

## Rate Limiter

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

Look for `traces.rate_limiter`, `traces.rate_limiter.storage` and
`traces.notifier` in `details`. These are registration counts. A zero can
mean the integration is disabled or Symfony has no matching service.
For a working limiter, expect either a named factory or a storage wrapper,
depending on the installed Symfony components.
