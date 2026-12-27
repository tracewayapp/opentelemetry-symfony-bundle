<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class TraceableStatementDbal4 extends AbstractStatementMiddleware
{
    public function __construct(
        Statement $statement,
        private readonly StatementTracer $tracer,
        private readonly string $sql,
    ) {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        if (!$this->tracer->shouldTrace('execute')) {
            return parent::execute();
        }

        return $this->tracer->traceStatement($this->sql, fn (): Result => parent::execute());
    }
}
