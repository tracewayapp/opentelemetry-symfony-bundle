<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command;

use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Traceway\OpenTelemetryBundle\Command\Support\LocalTracing;
use Traceway\OpenTelemetryBundle\Tracing;

#[AsCommand(name: 'traceway:debug:trace', description: 'Inspect a sample trace captured locally in memory')]
final class DebugTraceCommand extends DiagnosticCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('error', null, InputOption::VALUE_NONE, 'Simulate a handled failure in the child span');
    }

    protected function report(InputInterface $input): array
    {
        $exporter = new InMemoryExporter();
        $simulate = (bool) $input->getOption('error');
        LocalTracing::run(static function (Tracing $tracing) use ($simulate): void {
            $tracing->trace('traceway.request', static function () use ($tracing, $simulate): void {
                try {
                    $tracing->trace('traceway.work', static function () use ($simulate): void {
                        if ($simulate) {
                            throw new \DomainException('Simulated failure');
                        }
                    });
                } catch (\DomainException) {
                    // The sample request handles the failed operation and still succeeds.
                }
            });
        }, $exporter);

        // The synchronous processor exports the child before the parent.
        $spans = $exporter->getSpans();
        $child = $spans[0] ?? null;
        $root = $spans[1] ?? null;
        if (!$root instanceof SpanDataInterface || !$child instanceof SpanDataInterface || $child->getParentSpanId() !== $root->getSpanId() || $root->getTraceId() !== $child->getTraceId()) {
            return [self::FAILURE, 'Could not verify the local trace and parent relationship.', []];
        }

        $details = ['trace_id' => $root->getTraceId(), 'child.parent_span_id' => $child->getParentSpanId()];
        foreach (['root' => $root, 'child' => $child] as $key => $span) {
            $details[$key.'.name'] = $span->getName();
            $details[$key.'.span_id'] = $span->getSpanId();
            $details[$key.'.status'] = $span->getStatus()->getCode();
            $details[$key.'.duration_us'] = round(($span->getEndEpochNanos() - $span->getStartEpochNanos()) / 1000, 1);
        }

        return [self::SUCCESS, 'Captured a local trace in memory. No telemetry was sent.', $details];
    }

    protected function renderText(OutputInterface $output, string $message, array $details): void
    {
        $output->writeln($message);
        if ([] === $details) {
            return;
        }

        $output->writeln('Trace ID '.$details['trace_id']);
        foreach (['root' => '', 'child' => '  └─ '] as $key => $indent) {
            $output->writeln(\sprintf('%s%s  %s  %s  %.1f µs', $indent, $details[$key.'.name'], $details[$key.'.span_id'], $details[$key.'.status'], $details[$key.'.duration_us']));
        }
    }
}
