<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class TraceableConnectionDbal3 extends AbstractConnectionMiddleware
{
    public function __construct(
        private readonly Connection $connection,
        private readonly StatementTracer $tracer,
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new TraceableStatementDbal3(
            $this->tracer->onlyFailure('prepare', $sql, fn (string $statement): Statement => $this->connection->prepare($statement)),
            $this->tracer,
            $sql,
        );
    }

    public function query(string $sql): Result
    {
        if (null === $parent = $this->tracer->parentContext('query')) {
            return $this->connection->query($sql);
        }

        return $this->tracer->traceStatement($sql, fn (): Result => $this->connection->query($this->tracer->withContext($sql)), $parent);
    }

    public function exec(string $sql): int
    {
        if (null === $parent = $this->tracer->parentContext('exec')) {
            return (int) $this->connection->exec($sql);
        }

        return (int) $this->tracer->traceStatement($sql, fn () => $this->connection->exec($this->tracer->withContext($sql)), $parent);
    }

    public function beginTransaction(): bool
    {
        return (bool) $this->tracer->transaction('BEGIN', fn () => $this->connection->beginTransaction());
    }

    public function commit(): bool
    {
        return (bool) $this->tracer->transaction('COMMIT', fn () => $this->connection->commit());
    }

    public function rollBack(): bool
    {
        return (bool) $this->tracer->transaction('ROLLBACK', fn () => $this->connection->rollBack());
    }
}
