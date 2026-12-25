<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle\Command\Doctor\Check;

use Traceway\OpenTelemetryBundle\Util\UrlSanitizer;

/** @phpstan-type DetailValue scalar|null|array<int|string, scalar|null> */
final class CheckResult
{
    public readonly string $message;

    /** @var array<string, scalar|array<int|string, scalar|null>|null> */
    public readonly array $details;

    /**
     * @param array<string, scalar|array<int|string, scalar|null>|null> $details
     */
    private function __construct(
        public readonly string $name,
        public readonly Status $status,
        string $message,
        public readonly ?string $remediation = null,
        array $details = [],
    ) {
        // Endpoints may hold credentials, and reports get pasted into tickets and CI logs.
        $this->message = UrlSanitizer::sanitizeText($message);
        $this->details = array_map(static fn (mixed $value): mixed => \is_string($value) ? UrlSanitizer::sanitizeText($value) : $value, $details);
    }

    /**
     * @param array<string, scalar|array<int|string, scalar|null>|null> $details
     */
    public static function ok(string $name, string $message, array $details = []): self
    {
        return new self($name, Status::Ok, $message, null, $details);
    }

    /**
     * @param array<string, scalar|array<int|string, scalar|null>|null> $details
     */
    public static function warning(string $name, string $message, ?string $remediation = null, array $details = []): self
    {
        return new self($name, Status::Warning, $message, $remediation, $details);
    }

    /**
     * @param array<string, scalar|array<int|string, scalar|null>|null> $details
     */
    public static function error(string $name, string $message, ?string $remediation = null, array $details = []): self
    {
        return new self($name, Status::Error, $message, $remediation, $details);
    }

    /**
     * @param array<string, scalar|array<int|string, scalar|null>|null> $details
     */
    public static function info(string $name, string $message, array $details = []): self
    {
        return new self($name, Status::Info, $message, null, $details);
    }

    public static function skipped(string $name, string $reason): self
    {
        return new self($name, Status::Skipped, $reason);
    }
}
