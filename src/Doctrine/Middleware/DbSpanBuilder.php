<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver\Exception as DriverException;
use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanBuilderInterface;
use OpenTelemetry\API\Trace\SpanInterface;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\ContextInterface;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ServerAttributes;
use Traceway\OpenTelemetryBundle\Util\Redaction;
use Traceway\OpenTelemetryBundle\Util\SpanFailure;
use Traceway\OpenTelemetryBundle\Util\Utf8;

/**
 * @internal shared span-building logic for Doctrine connection and statement tracing
 */
final class DbSpanBuilder
{
    private const SYSTEMS_WITH_VENDOR_CODES = ['mysql', 'mariadb', 'sqlite', 'microsoft.sql_server', 'oracle.db', 'ibm.db2'];

    public static function create(
        TracerInterface $tracer,
        string $sql,
        bool $recordStatements,
        string $dbSystem,
        ?string $dbName,
        ?string $serverAddress,
        ?int $serverPort,
        bool $sanitizeStatements = false,
        int $maxStatementLength = 0,
        ?PreparedQuery $prepared = null,
    ): SpanBuilderInterface {
        $summary = null === $prepared ? SqlSummary::of($sql, $dbSystem) : ($prepared->summary ??= SqlSummary::of($sql, $dbSystem));
        $spanName = $summary->name($dbName, $dbSystem);

        $builder = $tracer->spanBuilder($spanName)
            ->setSpanKind(SpanKind::KIND_CLIENT)
            ->setAttribute(DbAttributes::DB_SYSTEM_NAME, $dbSystem)
            ->setAttribute(DbAttributes::DB_QUERY_SUMMARY, $spanName);

        if (null !== $summary->operation) {
            $builder->setAttribute(DbAttributes::DB_OPERATION_NAME, $summary->operation);
        }

        if (null !== $summary->collection) {
            $builder->setAttribute(DbAttributes::DB_COLLECTION_NAME, $summary->collection);
        }

        if (null !== $summary->storedProcedure) {
            $builder->setAttribute(DbAttributes::DB_STORED_PROCEDURE_NAME, $summary->storedProcedure);
        }

        if (null !== $dbName) {
            $builder->setAttribute(DbAttributes::DB_NAMESPACE, $dbName);
        }

        if ($recordStatements) {
            if ($sanitizeStatements && null !== $prepared) {
                // The application may change its redacted fields between executions.
                $text = Redaction::sensitive('db.query.text') ? Redaction::MASK : ($prepared->masked ??= SqlSummary::maskLiterals($sql, $dbSystem));
            } else {
                $text = Redaction::sql($sql, $dbSystem, $sanitizeStatements);
            }
            // A bulk INSERT or a long IN list would otherwise be megabytes on one span.
            $builder->setAttribute(DbAttributes::DB_QUERY_TEXT, $maxStatementLength > 0 && \strlen($text) > $maxStatementLength ? Utf8::cut($text, $maxStatementLength).'…' : Utf8::scrub($text));
        }

        if (null !== $serverAddress) {
            $builder->setAttribute(ServerAttributes::SERVER_ADDRESS, $serverAddress);
        }

        if (null !== $serverPort) {
            $builder->setAttribute(ServerAttributes::SERVER_PORT, $serverPort);
        }

        return $builder;
    }

    public static function startSpan(
        TracerInterface $tracer,
        string $sql,
        bool $recordStatements,
        string $dbSystem,
        ?string $dbName,
        ?string $serverAddress,
        ?int $serverPort,
        bool $sanitizeStatements = false,
        ?int $startTimestamp = null,
        int $maxStatementLength = 0,
        ?ContextInterface $parent = null,
        ?PreparedQuery $prepared = null,
    ): SpanInterface {
        try {
            $builder = self::create($tracer, $sql, $recordStatements, $dbSystem, $dbName, $serverAddress, $serverPort, $sanitizeStatements, $maxStatementLength, $prepared);
            if (null !== $parent) {
                $builder->setParent($parent);
            }
            if (null !== $startTimestamp) {
                $builder->setStartTimestamp($startTimestamp);
            }

            return $builder->startSpan();
        } catch (\Throwable) {
            return Span::getInvalid();
        }
    }

    /**
     * Records a failed operation: exception event, error.type, the database's error code, error status.
     */
    public static function recordFailure(SpanInterface $span, \Throwable $e, string $dbSystem): void
    {
        SpanFailure::record($span, $e);

        $statusCode = self::responseStatusCode($e, $dbSystem);
        if (null !== $statusCode) {
            $span->setAttribute(DbAttributes::DB_RESPONSE_STATUS_CODE, $statusCode);
        }
    }

    /** Semconv wants the most specific code: SQLSTATE on PostgreSQL, the vendor's own number on the systems that have one. */
    public static function responseStatusCode(\Throwable $e, string $dbSystem): ?string
    {
        if (!$e instanceof DriverException) {
            return null;
        }

        $vendorCode = $e->getCode();
        if (\in_array($dbSystem, self::SYSTEMS_WITH_VENDOR_CODES, true) && 0 !== $vendorCode) {
            return (string) $vendorCode;
        }

        $sqlState = $e->getSQLState();

        return '' === $sqlState ? null : $sqlState;
    }
}
