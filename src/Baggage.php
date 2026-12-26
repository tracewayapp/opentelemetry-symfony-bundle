<?php

declare(strict_types=1);

namespace Traceway\OpenTelemetryBundle;

use OpenTelemetry\API\Baggage\Baggage as SdkBaggage;
use OpenTelemetry\API\Globals;
use OpenTelemetry\Context\Context;
use OpenTelemetry\Context\ContextInterface;
use Symfony\Component\HttpFoundation\HeaderBag;
use Traceway\OpenTelemetryBundle\Util\HeaderBagGetter;
use Traceway\OpenTelemetryBundle\Util\Redaction;

final class Baggage implements BaggageInterface
{
    /** @param list<string> $allowedKeys */
    public function __construct(
        private readonly array $allowedKeys = [],
        private readonly int $maxEntries = 16,
        private readonly int $maxValueBytes = 256,
        private readonly int $maxBytes = 2048,
    ) {
    }

    /** @internal Restrict keys to a safe subset of W3C tokens. */
    public static function validKey(mixed $key): bool
    {
        return \is_string($key) && 1 === preg_match('/^[a-zA-Z][a-zA-Z0-9_.-]{0,63}$/D', $key);
    }

    public function get(string $key): ?string
    {
        return $this->all()[$key] ?? null;
    }

    public function all(): array
    {
        return [] === $this->allowedKeys || FiberContext::isUnbound() ? [] : $this->values(Context::getCurrent());
    }

    public function with(array $values, callable $operation): mixed
    {
        if ([] === $this->allowedKeys) {
            return $operation();
        }

        $context = FiberContext::isUnbound() ? Context::getRoot() : Context::getCurrent();
        $scope = self::replace($context, $this->values($context, $values))->activate();
        try {
            return $operation();
        } finally {
            $scope->detach();
        }
    }

    /**
     * Apply the size limit before invoking the SDK parser. Other propagators
     * still get a chance to read trace headers if baggage is too large.
     *
     * @internal
     *
     * @param HeaderBag|array<string, string> $headers
     */
    public function extract(HeaderBag|array $headers, ContextInterface $parent): ContextInterface
    {
        $getter = null;
        if ($headers instanceof HeaderBag) {
            $getter = new HeaderBagGetter();
            $parts = $headers->all('baggage');
            if ([] !== $parts) {
                $headers = clone $headers;
                $header = '';
                foreach ($parts as $part) {
                    if (!\is_string($part) || \strlen($part) + \strlen($header) + ('' === $header ? 0 : 1) > $this->maxBytes) {
                        $header = '';
                        break;
                    }
                    $header .= ('' === $header ? '' : ',').$part;
                }
                $headers->remove('baggage');
                if ('' !== $header) {
                    $headers->set('baggage', $header);
                }
            }
        } elseif (isset($headers['baggage']) && \strlen($headers['baggage']) > $this->maxBytes) {
            unset($headers['baggage']);
        }

        $context = Globals::propagator()->extract($headers, $getter, SdkBaggage::getEmpty()->storeInContext($parent));

        return $this->filtered($context);
    }

    /** @internal Preserve the span while dropping baggage metadata and unapproved values. */
    public function filtered(ContextInterface $context, bool $propagate = true): ContextInterface
    {
        return self::replace($context, $propagate ? $this->values($context) : []);
    }

    /**
     * Re-validate baggage on a pre-stamped message without replacing its producer trace.
     *
     * @internal
     *
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    public function filterHeaders(array $headers): array
    {
        $header = null;
        foreach ($headers as $key => $value) {
            if (0 === strcasecmp($key, 'baggage')) {
                $header = $value;
                unset($headers[$key]);
            }
        }
        if (null !== $header) {
            $context = $this->extract(['baggage' => $header], Context::getRoot());
            $out = [];
            Globals::propagator()->inject($out, null, $context);
            if (\is_array($out) && \is_string($out['baggage'] ?? null)) {
                $headers['baggage'] = $out['baggage'];
            }
        }

        return $headers;
    }

    /**
     * @param array<string, string|null> $overrides
     *
     * @return array<string, string>
     */
    private function values(ContextInterface $context, array $overrides = []): array
    {
        $remaining = $this->maxBytes;
        $baggage = SdkBaggage::fromContext($context);
        $values = [];
        // Limit work and choose which entries take precedence in configuration order.
        foreach ($this->allowedKeys as $key) {
            if (\count($values) >= $this->maxEntries) {
                break;
            }
            $value = \array_key_exists($key, $overrides) ? $overrides[$key] : $baggage->getValue($key);
            if (!\is_string($value) || \strlen($value) > $this->maxValueBytes || 0 !== preg_match('/[\x00-\x1f\x7f]/u', $value)
                || !self::validKey($key) || Redaction::sensitive($key) || Redaction::sensitive('baggage.'.$key) || Redaction::field($key, $value) !== $value) {
                continue;
            }

            $bytes = \strlen($key) + 1 + \strlen(rawurlencode($value)) + ([] === $values ? 0 : 1);
            if ($bytes <= $remaining) {
                $values[$key] = $value;
                $remaining -= $bytes;
            }
        }

        return $values;
    }

    /** @param array<string, string> $values */
    private static function replace(ContextInterface $context, array $values): ContextInterface
    {
        $builder = SdkBaggage::getBuilder();
        foreach ($values as $key => $value) {
            $builder->set($key, $value);
        }

        return $builder->build()->storeInContext($context);
    }
}
