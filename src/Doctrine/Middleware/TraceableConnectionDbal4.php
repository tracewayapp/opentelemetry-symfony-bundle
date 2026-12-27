<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class TraceableConnectionDbal4 extends AbstractConnectionMiddleware
{
    public function __construct(
        Connection $connection,
        private readonly StatementTracer $tracer,
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new TraceableStatementDbal4(
            $this->tracer->onlyFailure('prepare', $sql, fn (string $statement): Statement => parent::prepare($statement)),
            $this->tracer,
            $sql,
        );
    }

    public function query(string $sql): Result
    {
        if (!$this->tracer->shouldTrace('query')) {
            return parent::query($sql);
        }

        return $this->tracer->traceStatement($sql, fn (): Result => parent::query($this->tracer->withContext($sql)));
    }

    public function exec(string $sql): int
    {
        if (!$this->tracer->shouldTrace('exec')) {
            return (int) parent::exec($sql);
        }

        return (int) $this->tracer->traceStatement($sql, fn (): int|string => parent::exec($this->tracer->withContext($sql)));
    }

    public function beginTransaction(): void
    {
        $this->tracer->transaction('BEGIN', function (): void { parent::beginTransaction(); });
    }

    public function commit(): void
    {
        $this->tracer->transaction('COMMIT', function (): void { parent::commit(); });
    }

    public function rollBack(): void
    {
        $this->tracer->transaction('ROLLBACK', function (): void { parent::rollBack(); });
    }
}
