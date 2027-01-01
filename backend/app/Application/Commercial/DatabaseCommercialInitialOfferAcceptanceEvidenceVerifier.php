<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Verifies exact persisted onboarding acceptance; activation remains independently fail-closed. */
final readonly class DatabaseCommercialInitialOfferAcceptanceEvidenceVerifier implements CommercialInitialOfferAcceptanceEvidenceVerifier
{
    public function verifyAcceptance(CommercialInitialOfferAcceptanceBinding $binding): void
    {
        $row = DB::table('commercial_initial_offer_acceptances')->where('attempt_reference', $binding->attemptReference)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Initial commercial acceptance evidence is unavailable.');
        }
        try {
            $id = CanonicalIdentifier::fromString($binding->attemptReference)->value;
            $expected = json_encode(self::canonicalize($binding->toArray()),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $stored = is_string($row->accepted_binding ?? null)
                ? json_decode($row->accepted_binding, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (InvalidArgumentException|JsonException $exception) {
            throw new InvalidArgumentException('Initial commercial acceptance evidence is unavailable.', previous: $exception);
        }
        if ($row->attempt_reference !== $id
            || $row->acceptance_reference !== $binding->offer->acceptanceReference
            || $row->actor_reference !== $binding->actor->actor->value
            || ! is_array($stored) || json_encode(self::canonicalize($stored),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) !== $expected
            || ! is_string($row->binding_fingerprint)
            || ! hash_equals($row->binding_fingerprint, hash('sha256', $expected))) {
            throw new InvalidArgumentException('Initial commercial acceptance evidence is unavailable.');
        }
    }

    public function verify(CommercialSubscriptionActivationBinding $binding): void
    {
        (new FailClosedCommercialSubscriptionActivationEvidenceVerifier)->verify($binding);
    }

    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed>
     */
    private static function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalize($item);
            }
        }

        return $value;
    }
}
