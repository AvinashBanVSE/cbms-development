<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists an actor's acceptance of exact, separately offered Trial conversion terms. */
final readonly class CommercialTrialConversionAcceptanceStore
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function record(
        CommercialTrialConversionAcceptanceBinding $binding,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);
        if ($actor->value !== $binding->actor->value) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance actor is unavailable.');
        }
        new CommercialTrialConversionDefinition(
            $binding->currentTrial,
            $binding->currentRevision,
            $binding->replacement,
            $binding->selection,
            $binding->acceptanceReference,
        );

        return DB::transaction(function () use ($binding, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            // Resolve the quote after acquiring the shared catalogue change fence.
            // Resolving before this transaction could persist an acceptance for an
            // offer that was withdrawn between the read and the acceptance write.
            $selection = $binding->selection;
            $currentOffer = (new CommercialOfferResolver)->resolve(
                $selection->agreement->definition->providerReference,
                $selection->price->productReference,
                $selection->price->productVersion,
                $selection->price->commercialContextReference,
                $selection->price->eligibilityReference,
                $selection->termReference,
                $binding->replacement->effectiveFrom,
            );
            if ($currentOffer->snapshot() !== $selection->snapshot()) {
                throw new InvalidArgumentException('Accepted Trial conversion terms have changed.');
            }
            $trial = DB::table('commercial_subscriptions')->where('id', $binding->currentTrial->value)
                ->lockForUpdate()->first();
            if ($trial === null
                || $this->integerValue($trial->revision) !== $binding->currentRevision
                || $trial->state !== CommercialSubscriptionState::Trial->value
                || ! hash_equals($binding->currentTermsFingerprint,
                    $this->stringValue($trial->accepted_terms_fingerprint, 'Commercial Trial terms fingerprint'))
                || $trial->family !== $binding->replacement->family->value
                || $trial->subject_reference !== $binding->replacement->subjectReference
                || $trial->commercial_account_reference !== $binding->replacement->commercialAccountReference) {
                throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.');
            }
            $acceptedTerms = $this->decodeTerms($trial->accepted_terms);
            try {
                $persistedDefinition = new CommercialSubscriptionDefinition(
                    CommercialSubscriptionFamily::from($trial->family),
                    $this->stringValue($trial->subject_reference, 'Commercial Trial subject'),
                    $this->stringValue($trial->commercial_account_reference, 'Commercial Trial account'),
                    $this->stringValue($trial->product_reference, 'Commercial Trial Product'),
                    $this->integerValue($trial->product_version),
                    $acceptedTerms,
                    $this->dateValue($trial->effective_from),
                    $trial->effective_until === null ? null : $this->dateValue($trial->effective_until),
                );
            } catch (\Throwable $exception) {
                throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.',
                    previous: $exception);
            }
            $now = CarbonImmutable::now()->toDateTimeImmutable();
            if (! hash_equals($binding->currentTermsFingerprint, $persistedDefinition->termsFingerprint())
                || $persistedDefinition->effectiveUntil === null
                || $now < $persistedDefinition->effectiveFrom
                || $now >= $persistedDefinition->effectiveUntil) {
                throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.');
            }

            $snapshot = $binding->toArray();
            $fingerprint = $this->fingerprint($snapshot);
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                'commercial-trial-conversion-acceptance:'.$binding->currentTrial->value.':'
                    .$binding->acceptanceReference,
            ]);
            $existing = DB::table('commercial_trial_conversion_acceptances')
                ->where('trial_subscription_id', $binding->currentTrial->value)
                ->where('acceptance_reference', $binding->acceptanceReference)->lockForUpdate()->first();
            if ($existing !== null) {
                if (! hash_equals($fingerprint,
                    $this->stringValue($existing->binding_fingerprint, 'Commercial acceptance fingerprint'))) {
                    throw new InvalidArgumentException('Commercial Trial conversion acceptance reference conflicts.');
                }
                $id = CanonicalIdentifier::fromString($this->stringValue($existing->id,
                    'Commercial Trial acceptance identity'));
                $this->authority->verify('commercial_subscriptions.convert_trial', $actor,
                    ['acceptance_id' => $id->value, 'binding_fingerprint' => $fingerprint],
                    ['acceptance_id' => $id->value, 'binding_fingerprint' => $fingerprint, 'replay' => true], $reason);

                return $id;
            }

            $id = CanonicalIdentifier::generate();
            $this->authority->verify('commercial_subscriptions.convert_trial', $actor, [], [
                'acceptance_id' => $id->value,
                'binding_fingerprint' => $fingerprint,
                ...$snapshot,
            ], $reason);
            DB::table('commercial_trial_conversion_acceptances')->insert([
                'id' => $id->value,
                'trial_subscription_id' => $binding->currentTrial->value,
                'trial_revision' => $binding->currentRevision,
                'trial_terms_fingerprint' => $binding->currentTermsFingerprint,
                'replacement_terms_fingerprint' => $binding->replacement->termsFingerprint(),
                'actor_reference' => $actor->value,
                'acceptance_reference' => $binding->acceptanceReference,
                'binding_fingerprint' => $fingerprint,
                'accepted_binding' => $this->encode($snapshot),
                'reason' => $reason,
                'created_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    private function requireReason(string $reason): void
    {
        if (! mb_check_encoding($reason, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance reason is unavailable.');
        }
    }

    /** @param array<string,mixed> $snapshot */
    private function fingerprint(array $snapshot): string
    {
        return hash('sha256', $this->encode($this->canonicalize($snapshot)));
    }

    /** @return array<string,mixed> */
    private function decodeTerms(mixed $value): array
    {
        if (is_array($value)) {
            $decoded = $value;
        } else {
            if (! is_string($value)) {
                throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.');
            }
            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.',
                    previous: $exception);
            }
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.');
        }
        $terms = [];
        foreach ($decoded as $key => $term) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.');
            }
            $terms[$key] = $term;
        }

        return $terms;
    }

    /** @param array<string,mixed> $value
     * @return array<string,mixed>
     */
    private function canonicalize(array $value): array
    {
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalizeNested($item);
            }
        }

        return $value;
    }

    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed>
     */
    private function canonicalizeNested(array $value): array
    {
        if (! array_is_list($value)) {
            $map = [];
            foreach ($value as $key => $item) {
                if (! is_string($key)) {
                    throw new InvalidArgumentException('Commercial Trial conversion acceptance is unavailable.');
                }
                $map[$key] = $item;
            }

            return $this->canonicalize($map);
        }
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->canonicalizeNested($item);
            }
        }

        return $value;
    }

    /** @param array<string,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance is unavailable.', previous: $exception);
        }
    }

    private function integerValue(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! ctype_digit((string) $value)
            || (string) (int) $value !== (string) $value) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance is unavailable.');
        }

        return (int) $value;
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function dateValue(mixed $value): \DateTimeImmutable
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.');
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance source is unavailable.',
                previous: $exception);
        }
    }
}
