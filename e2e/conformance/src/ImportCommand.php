<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Conformance;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:import')]
final class ImportCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('fail');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        return $input->getOption('fail') ? throw new \RuntimeException('Import failed') : Command::SUCCESS;
    }
}
