<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Redis;

use Predis\Client;
use Predis\Command\CommandInterface;
use Predis\Response\ErrorInterface;

/** @internal Preserve the concrete client, including dynamic commands and executeRaw's by-reference error flag. */
class TraceablePredisClient extends Client
{
    private ?RedisTelemetry $telemetry = null;

    public function setTracewayTelemetry(RedisTelemetry $telemetry): void
    {
        // A container warmed by the CLI may run with different extensions under FPM.
        $this->telemetry = NativeRedisHooks::managedByContrib() ? null : $telemetry;
    }

    public function executeCommand(CommandInterface $command): mixed
    {
        $open = $this->telemetry?->start($command);
        $failure = null;
        $result = null;
        try {
            return $result = parent::executeCommand($command);
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            RedisTelemetry::finish($open, $failure, $result instanceof ErrorInterface);
        }
    }

    /** @param array<mixed> $arguments */
    public function executeRaw(array $arguments, &$error = null): mixed
    {
        $open = $this->telemetry?->start($arguments[0] ?? null);
        $failure = null;
        try {
            return parent::executeRaw($arguments, $error);
        } catch (\Throwable $e) {
            $failure = $e;

            throw $e;
        } finally {
            RedisTelemetry::finish($open, $failure, true === $error);
        }
    }
}
