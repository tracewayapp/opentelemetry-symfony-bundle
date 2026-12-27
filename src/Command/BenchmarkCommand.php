<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Traceway\OpenTelemetryBundle\Command\Support\LocalTracing;
use Traceway\OpenTelemetryBundle\Tracing;

#[AsCommand(name: 'traceway:benchmark', description: 'Measure local span overhead without exporting telemetry')]
final class BenchmarkCommand extends DiagnosticCommand
{
    protected function configure(): void
    {
        parent::configure();
        $this->addOption('iterations', null, InputOption::VALUE_REQUIRED, 'Number of measured calls, from 1 to 100000', '1000')
            ->setHelp('Compare a counter increment with the same callback inside a sampled internal span. The benchmark excludes processors, exporters and network latency.');
    }

    protected function report(InputInterface $input): array
    {
        $iterations = filter_var($input->getOption('iterations'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]);
        if (false === $iterations) {
            return [self::INVALID, 'Use an integer between 1 and 100000 for --iterations.', []];
        }

        $details = LocalTracing::run(static function (Tracing $tracing) use ($iterations): array {
            $counter = 0;
            $callback = static function () use (&$counter): void {
                ++$counter;
            };
            for ($i = 0; $i < 100; ++$i) {
                $tracing->trace('benchmark.work', $callback);
            }

            $start = hrtime(true);
            for ($i = 0; $i < $iterations; ++$i) {
                $callback();
            }
            $baseline = hrtime(true) - $start;

            gc_collect_cycles();
            $memory = memory_get_usage();
            $start = hrtime(true);
            for ($i = 0; $i < $iterations; ++$i) {
                $tracing->trace('benchmark.work', $callback);
            }
            $elapsed = hrtime(true) - $start;
            gc_collect_cycles();
            $retained = memory_get_usage() - $memory;
            if ($counter !== 100 + 2 * $iterations) {
                throw new \LogicException('Benchmark callback count mismatch.');
            }

            return [
                'iterations' => $iterations,
                'warmup_calls' => 100,
                'callback_ns_per_call' => round($baseline / $iterations, 1),
                'traced_ns_per_call' => round($elapsed / $iterations, 1),
                'overhead_ns_per_call' => round(($elapsed - $baseline) / $iterations, 1),
                'retained_bytes_delta' => $retained,
            ];
        });

        return [self::SUCCESS, 'Local span benchmark with no exporter. Timings are in nanoseconds per call.', $details];
    }
}
