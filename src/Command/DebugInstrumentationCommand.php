<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

#[AsCommand(name: 'traceway:debug:instrumentation', description: 'List instrumentation registered in the Symfony container')]
final class DebugInstrumentationCommand extends DiagnosticCommand
{
    /** @param array<string, int> $counts */
    public function __construct(private readonly array $counts = [])
    {
        parent::__construct();
    }

    protected function report(InputInterface $input): array
    {
        return [self::SUCCESS, 'Instrumentation registrations in the Symfony container', $this->counts];
    }
}
