<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Support;

use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckResult;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\NetworkCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\ProductionCheckInterface;
use Traceway\OpenTelemetryBundle\Command\Doctor\Check\SdkEnvironmentCheckInterface;

final class CheckRunner
{
    /** @param iterable<CheckInterface> $checks */
    public function __construct(
        private readonly iterable $checks,
        private readonly GlobalsAccessorInterface $globals,
        private readonly EnvReaderInterface $env,
        private readonly ParameterBagInterface $params,
    ) {
    }

    public function context(bool $skipNetwork, float $networkTimeoutSeconds = 1.0): CheckContext
    {
        return new CheckContext(
            $this->params,
            $this->env,
            $this->globals,
            $skipNetwork,
            $networkTimeoutSeconds,
        );
    }

    /** @param list<string> $only */
    public function run(bool $skipNetwork, array $only = [], float $networkTimeoutSeconds = 1.0, bool $production = false): RunReport
    {
        $context = $this->context($skipNetwork, $networkTimeoutSeconds);
        $completed = [];
        foreach ($this->selectChecks($only) as $check) {
            if (!$production && [] === $only && $check instanceof ProductionCheckInterface) {
                continue;
            }

            if ($skipNetwork && $check instanceof NetworkCheckInterface) {
                $completed[] = new CompletedCheck(
                    $check->name(),
                    $check->label(),
                    $check->group(),
                    CheckResult::skipped($check->name(), 'skipped by --skip-network'),
                );

                continue;
            }

            if ($check instanceof SdkEnvironmentCheckInterface && $this->env->has('OTEL_CONFIG_FILE')) {
                $completed[] = new CompletedCheck(
                    $check->name(),
                    $check->label(),
                    $check->group(),
                    CheckResult::skipped($check->name(), 'OTEL_CONFIG_FILE is set, so the SDK ignores its other variables'),
                );

                continue;
            }

            try {
                $result = $check->run($context);
            } catch (\Throwable $e) {
                $result = CheckResult::error(
                    $check->name(),
                    \sprintf('Check threw %s.', $e::class),
                    'Review the failing check locally. Exception messages can include credentials.',
                    ['exception_class' => $e::class],
                );
            }

            $completed[] = new CompletedCheck($check->name(), $check->label(), $check->group(), $result);
        }

        $groupOrder = [];
        foreach (\Traceway\OpenTelemetryBundle\Command\Doctor\Check\CheckGroup::cases() as $index => $group) {
            $groupOrder[$group->value] = $index;
        }
        usort($completed, static fn (CompletedCheck $a, CompletedCheck $b): int => $groupOrder[$a->group->value] <=> $groupOrder[$b->group->value]);

        return new RunReport($completed);
    }

    /**
     * Validate the entire selection before any check can contact a receiver.
     *
     * @param list<string> $only
     *
     * @return iterable<CheckInterface>
     */
    private function selectChecks(array $only): iterable
    {
        if ([] === $only) {
            return $this->checks;
        }

        $knownNames = $selected = [];
        foreach ($this->checks as $check) {
            $name = $check->name();
            $knownNames[] = $name;
            if (\in_array($name, $only, true)) {
                $selected[] = $check;
            }
        }

        $unknown = array_diff($only, $knownNames);
        if ([] !== $unknown) {
            throw new \InvalidArgumentException(\sprintf('Unknown check name(s) in --only: "%s". Available checks: %s.', implode('", "', $unknown), implode(', ', $knownNames)));
        }

        return $selected;
    }
}
