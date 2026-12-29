<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class TraceableStatementDbal4 extends AbstractStatementMiddleware
{
    private ?PreparedQuery $prepared = null;

    public function __construct(
        private readonly Statement $statement,
        private readonly StatementTracer $tracer,
        private readonly string $sql,
    ) {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        if (null === $parent = $this->tracer->parentContext('execute')) {
            return $this->statement->execute();
        }

        $prepared = \strlen($this->sql) <= SqlSummary::MAX_CACHED_SQL_LENGTH ? ($this->prepared ??= new PreparedQuery()) : null;

        return $this->tracer->traceStatement($this->sql, fn (): Result => $this->statement->execute(), $parent, $prepared);
    }
}
