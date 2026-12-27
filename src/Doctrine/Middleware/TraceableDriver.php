<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Traceway\OpenTelemetryBundle\Instrumentation\InstrumentationSwitchInterface;

final class TraceableDriver extends AbstractDriverMiddleware
{
    private readonly DbTracingOptions $options;

    public function __construct(
        Driver $driver,
        string $tracerName,
        bool $recordStatements,
        bool $onlyWithParent = false,
        ?DbSpanBudget $spanBudget = null,
        bool $sanitizeStatements = false,
        int $minDurationMs = 0,
        bool $propagateContext = false,
        int $maxStatementLength = 0,
        ?QueryDiagnostics $diagnostics = null,
        ?InstrumentationSwitchInterface $switch = null,
    ) {
        parent::__construct($driver);

        $this->options = new DbTracingOptions($tracerName, $recordStatements, $sanitizeStatements, $onlyWithParent, $spanBudget, $minDurationMs, $propagateContext, $maxStatementLength, $diagnostics, $switch);
    }

    public function connect(array $params): Connection
    {
        // One driver can serve several nodes (a primary and its replicas), so these belong to this connection attempt.
        $dbSystem = DbSystemResolver::forDriver($this, $params);
        $tracer = $this->tracerFor($dbSystem, $params);

        $connection = $tracer->onlyFailure('connect', 'CONNECT', fn (): Connection => parent::connect($params));

        $connectedSystem = DbSystemResolver::forConnection($dbSystem, $connection);
        if ($connectedSystem !== $dbSystem) {
            $tracer = $this->tracerFor($connectedSystem, $params);
        }

        return self::isDbal4()
            ? new TraceableConnectionDbal4($connection, $tracer)
            : new TraceableConnectionDbal3($connection, $tracer);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function tracerFor(string $dbSystem, array $params): StatementTracer
    {
        return new StatementTracer(
            $this->options,
            $dbSystem,
            DbSystemResolver::databaseName($params),
            DbSystemResolver::serverAddress($params, $dbSystem),
            DbSystemResolver::serverPort($params, $dbSystem),
        );
    }

    /**
     * VersionAwarePlatformDriver was removed in DBAL 4 — its absence signals DBAL 4+.
     */
    private static function isDbal4(): bool
    {
        /** @var bool|null $result */
        static $result = null;

        return $result ??= !interface_exists(\Doctrine\DBAL\VersionAwarePlatformDriver::class);
    }
}
