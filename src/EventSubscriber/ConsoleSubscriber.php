<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\EventSubscriber;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Contracts\Service\ResetInterface;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\MainSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SpanCustomization;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/**
 * Automatic console command instrumentation for Symfony using OpenTelemetry.
 *
 * Creates a root INTERNAL span per command (per OTel CLI semconv) with the
 * command name, exit code, and exception recording. Built-in Symfony
 * commands can be excluded.
 */
final class ConsoleSubscriber implements EventSubscriberInterface, ResetInterface
{
    use TracerAwareTrait;

    /** Worker commands whose span lasts as long as the process; excluded from tracing unless traces.console.trace_long_running_commands is true. */
    public const LONG_RUNNING_COMMANDS = ['messenger:consume', 'messenger:consume-messages'];

    /** @var \SplObjectStorage<Command, array{OpenSpan, bool}> */
    private \SplObjectStorage $commandSpans;

    /** @var array{OpenSpan, bool}|null Fallback for events with null command */
    private ?array $orphanSpan = null;

    /** @var string[] */
    private readonly array $excludedCommands;

    /**
     * @param string   $tracerName       Instrumentation library name
     * @param string[] $excludedCommands Command names to skip (e.g. cache:clear, assets:install)
     * @param bool     $recordArguments  Whether process.command_args holds the values of arguments and options
     */
    public function __construct(
        private readonly string $tracerName = 'opentelemetry-symfony',
        array $excludedCommands = [],
        private readonly bool $recordArguments = false,
        private readonly ?SpanCustomization $customization = null,
    ) {
        $this->excludedCommands = array_values($excludedCommands);
        $this->commandSpans = new \SplObjectStorage();
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['onCommand', 128],
            ConsoleEvents::ERROR => ['onError', 0],
            ConsoleEvents::TERMINATE => ['onTerminate', -128],
        ];
    }

    public function __destruct()
    {
        OpenSpan::drain($this);
    }

    public function reset(): void
    {
        $this->resetTracer();
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $command = $event->getCommand();
        $commandName = $this->resolveCommandName($command);

        // A self-export could contact the collector in offline mode or append a span to the JSON report.
        if (\in_array($commandName, ['traceway:test-export', 'traceway:debug:instrumentation', 'traceway:debug:config'], true)) {
            return;
        }
        if ('traceway:doctor' === $commandName) {
            $input = $event->getInput();
            if ($input->hasParameterOption(['--skip-network', '--production']) || 'json' === $input->getParameterOption('--format')) {
                return;
            }
        }

        if ($this->isExcluded($commandName) || !$this->isEnabled()) {
            return;
        }

        // Nested re-runs of the same Command instance must not leak the previous entry.
        if (null !== $command && $this->commandSpans->offsetExists($command)) {
            $this->commandSpans[$command][0]->end();
        }
        if (null === $command) {
            ($this->orphanSpan[0] ?? null)?->end();
        }

        $builder = $this->getTracer()
            ->spanBuilder($commandName)
            ->setSpanKind(SpanKind::KIND_INTERNAL)
            ->setAttribute('console.command', $commandName)
            ->setAttribute('process.executable.name', basename(\PHP_BINARY));

        $pid = getmypid();
        if (false !== $pid) {
            $builder->setAttribute('process.pid', $pid);
        }

        $args = $this->commandArgs($event->getInput(), $commandName);
        if ([] !== $args) {
            $builder->setAttribute('process.command_args', $args);
        }

        $span = $builder->startSpan();
        $this->customization?->apply($span, $event, $commandName);

        // A worker is no unit of work itself: what it handles gets main spans of its own.
        $context = \in_array($commandName, self::LONG_RUNNING_COMMANDS, true)
            ? LongRunningCommandSpan::storeIn(Context::getCurrent()->withContextValue($span), $span)
            : MainSpan::contextFor($span);

        $entry = [OpenSpan::activate($this, $span, $context), false];

        if (null !== $command) {
            $this->commandSpans[$command] = $entry;
        } else {
            $this->orphanSpan = $entry;
        }
    }

    public function onError(ConsoleErrorEvent $event): void
    {
        $entry = $this->resolveEntry($event->getCommand());
        if (null === $entry) {
            return;
        }

        [$open] = $entry;
        $span = $open->span;

        if (!$span->isRecording()) {
            return;
        }

        SpanFailure::record($span, $event->getError());

        $updated = [$open, true];
        $command = $event->getCommand();
        if (null !== $command && $this->commandSpans->offsetExists($command)) {
            $this->commandSpans[$command] = $updated;
        } else {
            $this->orphanSpan = $updated;
        }
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $command = $event->getCommand();
        $entry = $this->resolveEntry($command);
        if (null === $entry) {
            return;
        }

        [$open, $errorRecorded] = $entry;
        $span = $open->span;

        $exitCode = $event->getExitCode();
        $span->setAttribute('process.exit.code', $exitCode);

        if (Command::SUCCESS !== $exitCode && !$errorRecorded && $span->isRecording()) {
            $span->setAttribute('error.type', (string) $exitCode);
            $span->setStatus(StatusCode::STATUS_ERROR);
        }

        $open->end();

        if (null !== $command && $this->commandSpans->offsetExists($command)) {
            $this->commandSpans->offsetUnset($command);
        } else {
            $this->orphanSpan = null;
        }
    }

    /**
     * @return array{OpenSpan, bool}|null
     */
    private function resolveEntry(?Command $command): ?array
    {
        if (null !== $command && $this->commandSpans->offsetExists($command)) {
            return $this->commandSpans[$command];
        }

        return $this->orphanSpan;
    }

    /**
     * @return list<string>
     */
    private function commandArgs(InputInterface $input, string $commandName): array
    {
        $argv = $_SERVER['argv'] ?? null;
        if (ArgvInput::class === $input::class && \is_array($argv) && [] !== $argv) {
            $args = array_values(array_map(static fn (mixed $arg): string => \is_scalar($arg) ? (string) $arg : '', $argv));
        } else {
            // Run from code (Scheduler's RunCommandMessage, Application::find()->run()): argv belongs to another command.
            try {
                // The string form does not quote every option, so the tokens are better where Symfony gives them (7.1).
                $rawTokens = [$input, 'getRawTokens'];
                $tokens = \is_callable($rawTokens) ? $rawTokens() : null;
                $args = \is_array($tokens) ? array_values(array_filter($tokens, \is_string(...))) : self::tokenize((string) $input);
            } catch (\Throwable) {
                // ArrayInput takes null and objects, but cannot turn them into a string.
                $args = [$commandName];
            }
        }

        return array_map(Utf8::scrub(...), $this->recordArguments ? $args : self::redact($args, $commandName));
    }

    /**
     * Splits what InputInterface::__toString() put together, shell quoting included.
     *
     * @return list<string>
     */
    private static function tokenize(string $command): array
    {
        preg_match_all('/(?:[^\s\'"\\\\]++|\'[^\']*+\'|"(?:[^"\\\\]++|\\\\.)*+"|\\\\.)++/s', $command, $tokens);

        return array_map(
            static fn (string $token): string => preg_replace_callback('/\'([^\']*+)\'|"((?:[^"\\\\]++|\\\\.)*+)"|\\\\(.)/s', static fn (array $quoted): string => implode('', \array_slice($quoted, 1)), $token) ?? $token,
            $tokens[0],
        );
    }

    /**
     * Semconv: SHOULD NOT be collected by default without sanitization. Keeps the script, the command and option names.
     *
     * @param list<string> $args
     *
     * @return list<string>
     */
    private static function redact(array $args, string $commandName): array
    {
        $argv = $_SERVER['argv'] ?? null;
        $script = \is_array($argv) ? $argv[0] ?? null : null;

        $redacted = [];
        $onlyArguments = false;
        foreach ($args as $i => $arg) {
            $redacted[] = match (true) {
                $onlyArguments => 'REDACTED',
                $arg === $commandName, 0 === $i && $script === $arg, '--' === $arg => $arg,
                1 === preg_match('/^(--[^=]+)=/', $arg, $option) => $option[1].'=REDACTED',
                str_starts_with($arg, '--'), 1 === preg_match('/^-(?:v{1,3}|.)$/', $arg) => $arg,
                str_starts_with($arg, '-') => substr($arg, 0, 2).'REDACTED',
                default => 'REDACTED',
            };
            $onlyArguments = $onlyArguments || '--' === $arg;
        }

        return $redacted;
    }

    private function isExcluded(string $commandName): bool
    {
        return \in_array($commandName, $this->excludedCommands, true);
    }

    /**
     * @return non-empty-string
     */
    private function resolveCommandName(?Command $command): string
    {
        if (null === $command) {
            return '<unknown>';
        }

        $name = $command->getName();

        return (null !== $name && '' !== $name) ? $name : $command::class;
    }
}
