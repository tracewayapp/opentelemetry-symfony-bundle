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
        Connection $connection,
        private readonly StatementTracer $tracer,
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new TraceableStatementDbal3(
            $this->tracer->onlyFailure($sql, fn (): Statement => parent::prepare($this->tracer->withContext($sql))),
            $this->tracer,
            $sql,
        );
    }

    public function query(string $sql): Result
    {
        return $this->tracer->statement($sql, fn (): Result => parent::query($this->tracer->withContext($sql)));
    }

    public function exec(string $sql): int
    {
        return (int) $this->tracer->statement($sql, fn () => parent::exec($this->tracer->withContext($sql)));
    }

    public function beginTransaction(): bool
    {
        return (bool) $this->tracer->transaction('BEGIN', fn () => parent::beginTransaction());
    }

    public function commit(): bool
    {
        return (bool) $this->tracer->transaction('COMMIT', fn () => parent::commit());
    }

    public function rollBack(): bool
    {
        return (bool) $this->tracer->transaction('ROLLBACK', fn () => parent::rollBack());
    }
}
