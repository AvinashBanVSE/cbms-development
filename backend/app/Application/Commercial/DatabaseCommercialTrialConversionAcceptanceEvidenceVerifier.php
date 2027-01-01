<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Verifies immutable persisted acceptance of exact Trial conversion terms. */
final readonly class DatabaseCommercialTrialConversionAcceptanceEvidenceVerifier implements CommercialTrialConversionAcceptanceEvidenceVerifier
{
    public function verify(CommercialTrialConversionAcceptanceBinding $binding): void
    {
        $row = DB::table('commercial_trial_conversion_acceptances')
            ->where('trial_subscription_id', $binding->currentTrial->value)
            ->where('acceptance_reference', $binding->acceptanceReference)->sharedLock()->first();
        $acceptedBinding = $row === null ? null : self::decodeBinding($row->accepted_binding);
        $fingerprint = self::fingerprint($binding->toArray());
        if ($row === null
            || self::stringValue($row->trial_subscription_id ?? null) !== $binding->currentTrial->value
            || self::integerValue($row->trial_revision ?? null) !== $binding->currentRevision
            || ! hash_equals($binding->currentTermsFingerprint,
                self::stringValue($row->trial_terms_fingerprint ?? null))
            || ! hash_equals($binding->replacement->termsFingerprint(),
                self::stringValue($row->replacement_terms_fingerprint ?? null))
            || self::stringValue($row->actor_reference ?? null) !== $binding->actor->value
            || ! is_array($acceptedBinding)
            || ! hash_equals($fingerprint, self::stringValue($row->binding_fingerprint ?? null))
            || ! hash_equals($fingerprint, self::fingerprint($acceptedBinding))) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance evidence is unavailable.');
        }
    }

    /** @param array<string,mixed> $snapshot */
    private static function fingerprint(array $snapshot): string
    {
        try {
            return hash('sha256', json_encode(self::canonicalize($snapshot),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance evidence is unavailable.',
                previous: $exception);
        }
    }

    /** @return array<string,mixed>|null */
    private static function decodeBinding(mixed $value): ?array
    {
        if (! is_string($value)) {
            return null;
        }
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            return null;
        }
        $binding = [];
        foreach (array_keys($decoded) as $key) {
            if (! is_string($key)) {
                return null;
            }
            $binding[$key] = $decoded[$key];
        }

        return $binding;
    }

    /** @param array<string,mixed> $value
     * @return array<string,mixed>
     */
    private static function canonicalize(array $value): array
    {
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalizeNested($item);
            }
        }

        return $value;
    }

    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed>
     */
    private static function canonicalizeNested(array $value): array
    {
        if (! array_is_list($value)) {
            $map = [];
            foreach ($value as $key => $item) {
                if (! is_string($key)) {
                    throw new InvalidArgumentException('Commercial Trial conversion acceptance evidence is unavailable.');
                }
                $map[$key] = $item;
            }

            return self::canonicalize($map);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalizeNested($item);
            }
        }

        return $value;
    }

    private static function stringValue(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance evidence is unavailable.');
        }

        return $value;
    }

    private static function integerValue(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! ctype_digit((string) $value)
            || (string) (int) $value !== (string) $value) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance evidence is unavailable.');
        }

        return (int) $value;
    }
}
