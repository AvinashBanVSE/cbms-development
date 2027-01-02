<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

/** Immutable proposal terms for a Commercial Order or Scheduled Change. */
final readonly class CommercialOrderDefinition
{
    public string $termsFingerprint;

    public function __construct(
        public string $contextReference,
        public string $commercialAccountReference,
        public string $subjectReference,
        public string $operationReference,
        /** @var array<array-key,mixed> */
        public array $acceptedTerms,
        public ?DateTimeImmutable $effectiveAt,
        public ?DateTimeImmutable $expiresAt,
        public string $idempotencyKey,
    ) {
        foreach ([
            $contextReference => 'Commercial order context',
            $commercialAccountReference => 'Commercial order account',
            $subjectReference => 'Commercial order subject',
            $operationReference => 'Commercial order operation',
            $idempotencyKey => 'Commercial order idempotency key',
        ] as $value => $label) {
            self::reference($value, $label);
        }
        if ($acceptedTerms === [] || array_is_list($acceptedTerms)
            || $expiresAt !== null && $effectiveAt !== null && $expiresAt <= $effectiveAt) {
            throw new InvalidArgumentException('Commercial order terms or schedule is unavailable.');
        }
        self::assertSafeTerms($acceptedTerms);
        $this->termsFingerprint = self::fingerprint($acceptedTerms);
    }

    /** @param array<array-key,mixed> $terms */
    private static function assertSafeTerms(array $terms): void
    {
        foreach ($terms as $key => $value) {
            if (! is_string($key) || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $key) !== 1
                || preg_match('/(?:password|secret|token|otp|private[_-]?key|credential)/i', $key) === 1) {
                throw new InvalidArgumentException('Commercial order terms are unavailable.');
            }
            if (is_array($value)) {
                if (array_is_list($value)) {
                    foreach ($value as $item) {
                        if (is_array($item)) {
                            self::assertSafeTerms($item);
                        } elseif (! self::isCanonicalJsonScalar($item)) {
                            throw new InvalidArgumentException('Commercial order terms are unavailable.');
                        }
                    }
                } else {
                    self::assertSafeTerms($value);
                }
            } elseif (! self::isCanonicalJsonScalar($value)) {
                throw new InvalidArgumentException('Commercial order terms are unavailable.');
            }
        }
    }

    private static function isCanonicalJsonScalar(mixed $value): bool
    {
        return $value === null || is_bool($value) || is_int($value) || is_string($value)
            || (is_float($value) && is_finite($value));
    }

    /** @param array<array-key,mixed> $terms */
    private static function fingerprint(array $terms): string
    {
        try {
            return hash('sha256', json_encode(self::canonicalize($terms), JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial order terms are unavailable.', previous: $exception);
        }
    }

    private static function reference(string $value, string $label): void
    {
        if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
            || preg_match('/[\r\n\x00]/', $value) === 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $value) !== 1) {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
    }

    /**
     * @param  array<array-key,mixed>  $value
     * @return array<array-key,mixed>
     */
    private static function canonicalize(array $value): array
    {
        ksort($value);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalize($item);
            }
        }

        return $value;
    }
}
