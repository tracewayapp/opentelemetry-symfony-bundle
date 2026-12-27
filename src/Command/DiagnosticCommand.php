<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** @internal Diagnostic reports contain only explicitly selected, non-sensitive fields. */
abstract class DiagnosticCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('format', null, InputOption::VALUE_REQUIRED, 'Output format: text or json', 'text');
    }

    final protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $format = $input->getOption('format');
        if (!\in_array($format, ['text', 'json'], true)) {
            $output->writeln('Use --format=text or --format=json.');

            return self::INVALID;
        }

        [$exitCode, $message, $details] = $this->report($input);
        if ('json' === $format) {
            $payload = ['version' => 1, 'exit_code' => $exitCode, 'message' => $message, 'details' => (object) $details];
            $output->writeln(json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
        } else {
            $this->renderText($output, $message, $details);
        }

        return $exitCode;
    }

    /** @param array<string, scalar|null> $details */
    protected function renderText(OutputInterface $output, string $message, array $details): void
    {
        $output->writeln($message, OutputInterface::OUTPUT_RAW);
        foreach ($details as $name => $value) {
            $output->writeln(\sprintf('  %-42s %s', $name, \is_string($value) ? $value : json_encode($value, \JSON_THROW_ON_ERROR)), OutputInterface::OUTPUT_RAW);
        }
    }

    /** @return array{int, string, array<string, scalar|null>} */
    abstract protected function report(InputInterface $input): array;
}
