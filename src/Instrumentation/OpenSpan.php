<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Instrumentation;

use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\Context\ContextKeyInterface;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;
use Traceway\OpenTelemetryBundle\Util\MemoryLimit;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;

/**
 * An active span that is closed in nesting order, and at shutdown when its owner is never called back.
 *
 * @internal
 */
final class OpenSpan
{
    private const FATAL_ERRORS = [
        \E_ERROR => 'E_ERROR',
        \E_PARSE => 'E_PARSE',
        \E_CORE_ERROR => 'E_CORE_ERROR',
        \E_COMPILE_ERROR => 'E_COMPILE_ERROR',
        \E_USER_ERROR => 'E_USER_ERROR',
    ];

    /** @var ContextKeyInterface<self>|null Context lookups compare key identity, so the instance must be reused. */
    private static ?ContextKeyInterface $key = null;

    /** @var array<int, self> Not yet ended, in opening order. */
    private static array $open = [];

    private static bool $shutdownRegistered = false;

    /** End time to use when the span is closed by drain() or at shutdown instead of by its owner. */
    public ?int $endTimestamp = null;

    /** What the span fails with unless its owner is called back and decides otherwise. */
    public ?\Throwable $failure = null;

    /** @var \WeakReference<\Throwable>|null Remember a handled stream failure without keeping its stack alive. */
    public ?\WeakReference $recordedFailure = null;

    private ?ScopeInterface $scope = null;
    private ?ContextInterface $context = null;

    /** @var \WeakReference<\Fiber<mixed, mixed, mixed, mixed>>|null A span may outlive the one its fiber was started in. */
    private readonly ?\WeakReference $fiber;

    private function __construct(
        public readonly SpanInterface $span,
        private readonly int $ownerId,
        private readonly ?self $parent,
        private readonly ?string $abandonedMessage,
    ) {
        $this->fiber = self::currentFiber();
    }

    /**
     * @param string|null $abandonedMessage When set, an enclosing span that closes first marks this one as failed with it
     */
    public static function activate(object $owner, SpanInterface $span, ?ContextInterface $context = null, ?string $abandonedMessage = null): self
    {
        $current = Context::getCurrent();
        $open = new self($span, spl_object_id($owner), $current->get(self::key()), $abandonedMessage);
        $open->attach($context ?? $current->withContextValue($span));

        self::$open[spl_object_id($open)] = $open;
        self::registerShutdown();

        return $open;
    }

    /** Detaches the scope, closing first whatever was left active inside it. */
    public function detach(): void
    {
        if (null === $scope = $this->scope) {
            return;
        }

        // Nothing is left open inside when the context is still the one this span set.
        if (Context::getCurrent() !== $this->context) {
            $this->closeInside(false);
            $this->detachForeignScopes();
        }
        $this->scope = null;
        // The context points back to this span. Break the cycle as soon as its scope is detached.
        $this->context = null;
        // The SDK's debug scopes give a notice when something is out of order, which Symfony turns into an exception.
        @$scope->detach();
    }

    /** Makes a detached span active again, for work of its owner that runs later. */
    public function resume(ContextInterface $context): void
    {
        if (null === $this->scope) {
            $this->attach($context);
        }
    }

    public function end(?int $timestamp = null): void
    {
        $span = $this->release();
        MainSpanTotals::writeTo($span);
        $span->end($timestamp);
    }

    /** Detaches the scope and leaves ending the span to the caller. */
    public function release(): SpanInterface
    {
        $this->detach();
        unset(self::$open[spl_object_id($this)]);

        return $this->span;
    }

    /** Closes the spans opened inside this one that can only still be active because an exception skipped their end. */
    public function closeAbandoned(?\Throwable $cause = null): void
    {
        if (null !== $this->scope) {
            $this->closeInside(true, $cause);
        }
    }

    /** Ends every span the owner still has open, newest first. */
    public static function drain(object $owner): void
    {
        $ownerId = spl_object_id($owner);
        foreach (array_reverse(self::$open) as $open) {
            if ($open->ownerId === $ownerId) {
                $open->endUnfinished();
            }
        }
    }

    /** Ends the span in place of its owner, unless that is done. */
    public function endUnfinished(): void
    {
        if (!isset(self::$open[spl_object_id($this)])) {
            return;
        }

        if (null !== $this->failure) {
            SpanFailure::mark($this->span, $this->failure);
        }

        $this->end($this->endTimestamp);
    }

    /** @internal runs at shutdown; public for tests */
    public static function closeAll(): void
    {
        $error = error_get_last();
        $fatal = null !== $error && isset(self::FATAL_ERRORS[$error['type']]) ? $error : null;

        MemoryLimit::raiseIfExhausted();

        foreach (array_reverse(self::$open) as $open) {
            if (null !== $fatal && null === $open->endTimestamp) {
                $open->span->setAttribute(ErrorAttributes::ERROR_TYPE, self::FATAL_ERRORS[$fatal['type']]);
                // An uncaught exception's message goes on with a stack trace, arguments included.
                $open->span->setStatus(StatusCode::STATUS_ERROR, SpanFailure::text(strstr($fatal['message'], "\nStack trace:", true) ?: $fatal['message']));
            }
            $open->endUnfinished();
        }
    }

    private function attach(ContextInterface $context): void
    {
        $this->context = $context->with(self::key(), $this);
        $this->scope = $this->context->activate();
    }

    /** Scopes the application left attached inside this one, mostly because an exception skipped their detach(). */
    private function detachForeignScopes(): void
    {
        if (self::currentFiber() !== $this->fiber) {
            return;
        }

        while (null !== ($top = Context::storage()->scope()) && $top->context() !== $this->context && $top->context()->get(self::key()) === $this) {
            $top->detach();
        }
    }

    /** @return \WeakReference<\Fiber<mixed, mixed, mixed, mixed>>|null the same instance for the same fiber */
    private static function currentFiber(): ?\WeakReference
    {
        /** @var \Fiber<mixed, mixed, mixed, mixed>|null $fiber */
        $fiber = \Fiber::getCurrent();

        return null === $fiber ? null : \WeakReference::create($fiber);
    }

    private function closeInside(bool $abandonedOnly, ?\Throwable $cause = null): void
    {
        foreach (array_reverse(self::$open) as $open) {
            if ($open === $this) {
                return;
            }
            if (null === $open->scope || $open->fiber !== $this->fiber || ($abandonedOnly && null === $open->abandonedMessage) || !$open->isInside($this)) {
                continue;
            }
            $open->markAbandoned($cause);
            $open->end();
        }
    }

    public function markAbandoned(?\Throwable $cause): void
    {
        if (null !== $this->abandonedMessage) {
            $this->span->setAttribute(ErrorAttributes::ERROR_TYPE, null === $cause ? ErrorAttributes::ERROR_TYPE_VALUE_OTHER : ErrorTypeResolver::resolve($cause));
            $this->span->setStatus(StatusCode::STATUS_ERROR, $this->abandonedMessage);
        }
    }

    private function isInside(self $outer): bool
    {
        for ($open = $this->parent; null !== $open; $open = $open->parent) {
            if ($open === $outer) {
                return true;
            }
        }

        return false;
    }

    // The SDK moves its own shutdown to the end of the queue, so these spans still reach the exporter.
    private static function registerShutdown(): void
    {
        if (!self::$shutdownRegistered) {
            // Autoload now. After memory exhaustion even loading the helper can trigger a second fatal error.
            class_exists(MemoryLimit::class);
            self::$shutdownRegistered = true;
            register_shutdown_function(self::closeAll(...));
        }
    }

    /** @return ContextKeyInterface<self> */
    private static function key(): ContextKeyInterface
    {
        return self::$key ??= Context::createKey(self::class);
    }
}
