<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Doctrine\Metrics;

use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Metrics\HistogramInterface;
use OpenTelemetry\API\Metrics\MeterInterface;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\DbSpanBuilder;
use Traceway\OpenTelemetryBundle\Doctrine\Middleware\SqlSummary;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Metrics\DurationBoundaries;
use Traceway\OpenTelemetryBundle\OpenTelemetryBundle;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;

/**
 * Emits OpenTelemetry metrics for Doctrine DBAL operations.
 *
 * Bound to a single Doctrine connection at construction time so the per-connection
 * context (db.system.name, db.namespace, server.{address,port}) only resolves once.
 * Shared by {@see MeteredConnectionDbal3}, {@see MeteredConnectionDbal4} and their
 * statement counterparts; one recorder instance per connection.
 *
 * Metric: db.client.operation.duration (Histogram, seconds) — semconv Stable.
 *
 * Not a container service (constructed per connection by MeteredDriver), so it
 * deliberately does not implement ResetInterface: services_resetter never sees it.
 */
final class DbMetricRecorder
{
    private ?MeterInterface $meter = null;
    private ?HistogramInterface $duration = null;

    public function __construct(
        private readonly string $meterName,
        private readonly string $dbSystem,
        private readonly ?string $dbName,
        private readonly ?string $serverAddress,
        private readonly ?int $serverPort,
    ) {
    }

    public function record(string $sql, int|float $start, ?\Throwable $exception): void
    {
        try {
            if (FiberContext::isUnbound()) {
                return;
            }

            $attributes = $this->baseAttributes();

            $summary = SqlSummary::of($sql, $this->dbSystem);
            if (null !== $summary->operation) {
                $attributes['db.operation.name'] = $summary->operation;
            }

            if (null !== $summary->collection) {
                $attributes['db.collection.name'] = $summary->collection;
            }

            if (null !== $summary->storedProcedure) {
                $attributes['db.stored_procedure.name'] = $summary->storedProcedure;
            }

            $attributes['db.query.summary'] = $summary->name($this->dbName, $this->dbSystem);

            if (null !== $exception) {
                $attributes['error.type'] = ErrorTypeResolver::resolve($exception);

                $statusCode = DbSpanBuilder::responseStatusCode($exception, $this->dbSystem);
                if (null !== $statusCode) {
                    $attributes['db.response.status_code'] = $statusCode;
                }
            }

            $durationSeconds = (hrtime(true) - $start) / 1_000_000_000;
            $this->getDurationHistogram()->record($durationSeconds, $attributes);
        } catch (\Throwable) {
        }
    }

    /**
     * @return array<non-empty-string, string|int>
     */
    private function baseAttributes(): array
    {
        $attributes = [
            'db.system.name' => $this->dbSystem,
        ];

        if (null !== $this->dbName) {
            $attributes['db.namespace'] = $this->dbName;
        }
        if (null !== $this->serverAddress) {
            $attributes['server.address'] = $this->serverAddress;
        }
        if (null !== $this->serverPort) {
            $attributes['server.port'] = $this->serverPort;
        }

        return $attributes;
    }

    private function getDurationHistogram(): HistogramInterface
    {
        return $this->duration ??= $this->getMeter()->createHistogram(
            'db.client.operation.duration',
            's',
            'Duration of database client operations',
            ['ExplicitBucketBoundaries' => DurationBoundaries::DB_SECONDS],
        );
    }

    private function getMeter(): MeterInterface
    {
        return $this->meter ??= Globals::meterProvider()->getMeter(
            $this->meterName,
            OpenTelemetryBundle::version(),
            OpenTelemetryBundle::SCHEMA_URL,
        );
    }
}
