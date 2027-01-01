<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists the exact authenticated onboarding offer accepted for one creation attempt. */
final readonly class CommercialInitialOfferAcceptanceStore
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function record(CommercialInitialOfferAcceptanceBinding $binding, string $reason): void
    {
        if (DB::transactionLevel() < 1 || ! mb_check_encoding($reason, 'UTF-8')
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Initial commercial acceptance evidence is unavailable.');
        }
        SecurityChangeFence::assertHeld();
        $attempt = DB::table('execution_attempts')->where('id', $binding->attemptReference)
            ->where('owner', 'business-identity')->where('operation', $binding->plan->operation())
            ->where('context_key', $binding->actor->context->value)->where('request_binding', $binding->plan->binding($binding->actor))
            ->where('status', 'pending')->lockForUpdate()->first();
        if ($attempt === null) {
            throw new InvalidArgumentException('Initial commercial acceptance attempt is unavailable.');
        }
        $snapshot = $binding->toArray();
        $this->authority->verify('commercial_subscriptions.initial_activation', $binding->actor->account, [], [
            'attempt' => $binding->attemptReference,
            'subject' => $binding->offer->subscription->subjectReference,
            'account' => $binding->offer->subscription->commercialAccountReference,
            'provider' => $binding->offer->provider?->value,
            'context' => $binding->offer->commercialContext,
            'provider_agreement' => $binding->offer->providerAgreementReference,
            'provider_agreement_version' => $binding->offer->providerAgreementVersion,
            'family' => $binding->offer->subscription->family->value,
            'product' => $binding->offer->subscription->productReference,
            'version' => $binding->offer->subscription->productVersion,
            'terms' => $binding->offer->subscription->termsFingerprint(),
            'activation' => $binding->offer->activation->value,
            'from' => CommercialInstant::encode($binding->offer->subscription->effectiveFrom),
            'until' => $binding->offer->subscription->effectiveUntil === null
                ? null : CommercialInstant::encode($binding->offer->subscription->effectiveUntil),
            'acceptance' => $binding->offer->acceptanceReference,
            'evidence' => $binding->offer->activationEvidence,
            'configuration' => $binding->offer->configurationReference,
            'configuration_version' => $binding->offer->configurationVersion,
            'user_pool' => $binding->offer->capacity->user,
            'provider_pool' => $binding->offer->capacity->providerCustomer,
            'capacity_bindings' => array_map(
                static fn (CommercialCapacityVersionBinding $capacity): array => $capacity->toArray(),
                $binding->capacityBindings,
            ),
            'seconds' => $binding->offer->reservationSeconds,
        ], $reason);
        $encoded = $this->encode($this->canonicalize($snapshot));
        $fingerprint = hash('sha256', $encoded);
        $existing = DB::table('commercial_initial_offer_acceptances')
            ->where('attempt_reference', $binding->attemptReference)->lockForUpdate()->first();
        if ($existing !== null) {
            if (! is_string($existing->binding_fingerprint)
                || ! hash_equals($fingerprint, $existing->binding_fingerprint)
                || $this->canonicalStored($existing->accepted_binding) !== $encoded
                || $existing->actor_reference !== $binding->actor->actor->value) {
                throw new InvalidArgumentException('Initial commercial acceptance attempt conflicts.');
            }

            return;
        }
        DB::table('commercial_initial_offer_acceptances')->insert([
            'attempt_reference' => $binding->attemptReference,
            'acceptance_reference' => $binding->offer->acceptanceReference,
            'actor_reference' => $binding->actor->actor->value,
            'binding_fingerprint' => $fingerprint,
            'accepted_binding' => $encoded,
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    /** @param array<array-key,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Initial commercial acceptance evidence is unavailable.', previous: $exception);
        }
    }

    /** @param array<array-key,mixed> $value
     * @return array<array-key,mixed>
     */
    private function canonicalize(array $value): array
    {
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = array_is_list($item) ? $this->canonicalizeList($item) : $this->canonicalize($item);
            }
        }

        return $value;
    }

    /** @param list<mixed> $value
     * @return list<mixed>
     */
    private function canonicalizeList(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = array_is_list($item) ? $this->canonicalizeList($item) : $this->canonicalize($item);
            }
        }

        return $value;
    }

    private function canonicalStored(mixed $value): ?string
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

        return $this->encode($this->canonicalize($decoded));
    }
}
