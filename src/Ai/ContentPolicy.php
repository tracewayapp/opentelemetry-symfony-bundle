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
use Traceway\OpenTelemetryBundle\FiberContext;

/** @internal Applies equally to permanent capture and to one-off diagnostic requests. */
final class ContentPolicy implements EventSubscriberInterface
{
    /** @var ContextKeyInterface<bool>|null */
    private static ?ContextKeyInterface $blocked = null;

    /** @var ContextKeyInterface<bool>|null */
    private static ?ContextKeyInterface $message = null;

    /** @var \WeakMap<InputInterface, string|null> */
    private \WeakMap $activeCommands;

    /**
     * @param list<string> $routes
     * @param list<string> $commands
     * @param list<string> $includedRoutes
     * @param list<string> $includedCommands
     */
    public function __construct(
        private readonly ?RequestStack $requests,
        private readonly array $routes,
        private readonly array $commands,
        private readonly array $includedRoutes = [],
        private readonly array $includedCommands = [],
        private readonly bool $includeMessages = false,
    ) {
        // A worker may reset services after every message while the command remains active.
        $this->activeCommands = new \WeakMap();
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
        $this->activeCommands[$event->getInput()] = $event->getCommand()?->getName();
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        unset($this->activeCommands[$event->getInput()]);
    }

    public static function block(ContextInterface $context): ContextInterface
    {
        return $context->with(self::$blocked ??= Context::createKey(self::class), true);
    }

    public static function forMessage(ContextInterface $context, bool $included): ContextInterface
    {
        return $context->with(self::$message ??= Context::createKey(self::class.'.message'), $included);
    }

    public function denied(): bool
    {
        if (FiberContext::isUnbound()) {
            return true;
        }

        $context = Context::getCurrent();
        if (null !== self::$blocked && $context->get(self::$blocked)) {
            return true;
        }

        $selective = $this->includeMessages || [] !== $this->includedRoutes || [] !== $this->includedCommands;
        $selected = false;
        foreach ($this->activeCommands as $command) {
            if (null === $command || OperationPattern::matches($command, $this->commands)) {
                return true;
            }
            $selected = OperationPattern::matches($command, $this->includedCommands);
        }

        if (($selective || [] !== $this->routes) && null !== $this->requests) {
            foreach ([$this->requests->getMainRequest(), $this->requests->getCurrentRequest()] as $request) {
                if (null !== $request) {
                    $route = $request->attributes->get('_route');
                    if (!\is_string($route) || OperationPattern::matches($route, $this->routes)) {
                        return true;
                    }
                    $selected = OperationPattern::matches($route, $this->includedRoutes);
                }
            }
        }

        // In a worker it is the handled message that must match, even when
        // the surrounding messenger:consume command matches a command rule.
        $message = null === self::$message ? null : $context->get(self::$message);

        return $selective && !($message ?? $selected);
    }
}
