<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Ai;

use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/** @internal Applies equally to permanent capture and to one-off diagnostic requests. */
final class ContentPolicy implements EventSubscriberInterface
{
    /** @var ContextKeyInterface<bool>|null */
    private static ?ContextKeyInterface $blocked = null;

    /** @var \WeakMap<InputInterface, true> */
    private \WeakMap $excluded;

    /**
     * @param list<string> $routes
     * @param list<string> $commands
     */
    public function __construct(
        private readonly ?RequestStack $requests,
        private readonly array $routes,
        private readonly array $commands,
    ) {
        // A worker may reset services after every message while the command remains active.
        $this->excluded = new \WeakMap();
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onCommand', \PHP_INT_MAX],
            ConsoleEvents::TERMINATE => ['onTerminate', \PHP_INT_MIN],
        ];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $name = $event->getCommand()?->getName();
        if (null === $name || \in_array($name, $this->commands, true)) {
            $this->excluded[$event->getInput()] = true;
        }
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        unset($this->excluded[$event->getInput()]);
    }

    public static function block(ContextInterface $context): ContextInterface
    {
        return $context->with(self::$blocked ??= Context::createKey(self::class), true);
    }

    public function denied(): bool
    {
        if (0 !== \count($this->excluded) || (null !== self::$blocked && Context::getCurrent()->get(self::$blocked))) {
            return true;
        }

        if ([] !== $this->routes && null !== $this->requests) {
            foreach ([$this->requests->getMainRequest(), $this->requests->getCurrentRequest()] as $request) {
                if (null !== $request) {
                    $route = $request->attributes->get('_route');
                    if (null === $route || \in_array($route, $this->routes, true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
