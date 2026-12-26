<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Redis;

use OpenTelemetry\API\Trace\Span;
use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\Context;
use OpenTelemetry\SemConv\Attributes\DbAttributes;
use OpenTelemetry\SemConv\Attributes\ErrorAttributes;
use Predis\Command\CommandInterface;
use Traceway\OpenTelemetryBundle\FiberContext;
use Traceway\OpenTelemetryBundle\Instrumentation\Health;
use Traceway\OpenTelemetryBundle\Instrumentation\LongRunningCommandSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\OpenSpan;
use Traceway\OpenTelemetryBundle\Instrumentation\SampledOut;
use Traceway\OpenTelemetryBundle\Instrumentation\TracerAwareTrait;
use Traceway\OpenTelemetryBundle\Util\ErrorTypeResolver;

/** @internal Never collect keys, command arguments, connection strings or Redis error messages. */
final class RedisTelemetry
{
    use TracerAwareTrait;

    /** Bound raw or custom command IDs to known operations. Also used to select native methods. */
    public const COMMANDS = [
        'APPEND', 'AUTH', 'BITCOUNT', 'BLPOP', 'BRPOP', 'DBSIZE', 'DECR', 'DECRBY', 'DEL', 'DISCARD',
        'EVAL', 'EVALSHA', 'EXEC', 'EXISTS', 'EXPIRE', 'EXPIREAT', 'GET', 'GETDEL', 'GETEX', 'GETSET',
        'HDEL', 'HEXISTS', 'HGET', 'HGETALL', 'HINCRBY', 'HKEYS', 'HLEN', 'HMGET', 'HMSET', 'HSCAN',
        'HSET', 'HSETNX', 'HVALS', 'INCR', 'INCRBY', 'INCRBYFLOAT', 'INFO', 'KEYS', 'LINDEX', 'LLEN',
        'LPOP', 'LPUSH', 'LRANGE', 'LREM', 'LTRIM', 'MGET', 'MSET', 'MSETNX', 'MULTI', 'PERSIST',
        'PEXPIRE', 'PING', 'PSETEX', 'PTTL', 'PUBLISH', 'RENAME', 'RPOP', 'RPUSH', 'SADD', 'SCAN',
        'SCARD', 'SCRIPT', 'SELECT', 'SET', 'SETEX', 'SETNX', 'SISMEMBER', 'SMEMBERS', 'SPOP', 'SREM',
        'SSCAN', 'STRLEN', 'TTL', 'TYPE', 'UNLINK', 'UNWATCH', 'WATCH', 'XACK', 'XADD', 'XDEL', 'XLEN',
        'XRANGE', 'XREAD', 'XREADGROUP', 'XTRIM', 'ZADD', 'ZCARD', 'ZCOUNT', 'ZINCRBY', 'ZRANGE',
        'ZRANGEBYSCORE', 'ZRANK', 'ZREM', 'ZREMRANGEBYSCORE', 'ZREVRANGE', 'ZSCAN', 'ZSCORE',
    ];

    public function __construct(private readonly string $tracerName)
    {
    }

    public function start(mixed $command): ?OpenSpan
    {
        try {
            if (FiberContext::isUnbound()) {
                return null;
            }

            $context = Context::getCurrent();
            $parent = Span::fromContext($context);
            if (!$parent->getContext()->isValid() || SampledOut::is($parent) || LongRunningCommandSpan::isCurrent($context) || !$this->isEnabled()) {
                return null;
            }

            $id = $command instanceof CommandInterface ? $command->getId() : $command;
            $operation = \is_string($id) && \strlen($id) <= 32 ? strtoupper($id) : '';
            if (!\in_array($operation, self::COMMANDS, true)) {
                $operation = '_OTHER';
            }

            $span = $this->getTracer()->spanBuilder($operation)
                ->setSpanKind(SpanKind::KIND_CLIENT)
                ->setAttribute(DbAttributes::DB_SYSTEM_NAME, 'redis')
                ->setAttribute(DbAttributes::DB_OPERATION_NAME, $operation)
                ->startSpan();

            return OpenSpan::activate($this, $span);
        } catch (\Throwable) {
            Health::record('redis.start.failure');

            return null;
        }
    }

    public static function finish(?OpenSpan $open, ?\Throwable $exception, bool $errorResponse = false): void
    {
        if (null === $open) {
            return;
        }

        try {
            if (null !== $exception || $errorResponse) {
                $open->span->setAttribute(ErrorAttributes::ERROR_TYPE, null !== $exception ? ErrorTypeResolver::resolve($exception) : 'redis.error')
                    ->setStatus(StatusCode::STATUS_ERROR);
            }
        } catch (\Throwable) {
            Health::record('redis.status.failure');
        } finally {
            try {
                $open->end();
            } catch (\Throwable) {
                Health::record('redis.end.failure');
            }
        }
    }

    public function reset(): void
    {
        OpenSpan::drain($this);
        $this->resetTracer();
    }
}
