<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Binds one activation attempt to the exact accepted subscription terms and evidence references. */
final readonly class CommercialSubscriptionActivationBinding
{
    public function __construct(
        public CanonicalIdentifier $subscription,
        public int $expectedRevision,
        public CommercialSubscriptionDefinition $acceptedSubscription,
        public CanonicalIdentifier $actor,
        public string $activationConditionReference,
        public string $evidenceReference,
        public ?CommercialSubscriptionReplacementCutoverBinding $replacementCutover = null,
        public ?CommercialSubscriptionProviderMigrationCutoverBinding $providerMigrationCutover = null,
    ) {
        if ($expectedRevision < 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $activationConditionReference) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $evidenceReference) !== 1
            || ($replacementCutover !== null && $providerMigrationCutover !== null)
            || ($providerMigrationCutover !== null
                && ($providerMigrationCutover->targetSubscription->value !== $subscription->value
                    || $providerMigrationCutover->targetRevision !== $expectedRevision
                    || $providerMigrationCutover->actor->value !== $actor->value))) {
            throw new InvalidArgumentException('Commercial subscription activation evidence is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $binding = [
            'subscription_id' => $this->subscription->value,
            'expected_revision' => $this->expectedRevision,
            'family' => $this->acceptedSubscription->family->value,
            'subject_reference' => $this->acceptedSubscription->subjectReference,
            'commercial_account_reference' => $this->acceptedSubscription->commercialAccountReference,
            'product_reference' => $this->acceptedSubscription->productReference,
            'product_version' => $this->acceptedSubscription->productVersion,
            'accepted_terms_fingerprint' => $this->acceptedSubscription->termsFingerprint(),
            'effective_from' => CommercialInstant::encode($this->acceptedSubscription->effectiveFrom),
            'effective_until' => $this->acceptedSubscription->effectiveUntil === null
                ? null : CommercialInstant::encode($this->acceptedSubscription->effectiveUntil),
            'actor_reference' => $this->actor->value,
            'activation_condition_reference' => $this->activationConditionReference,
            'evidence_reference' => $this->evidenceReference,
        ];
        if ($this->replacementCutover !== null) {
            $binding['replacement_cutover'] = $this->replacementCutover->toArray();
        }
        if ($this->providerMigrationCutover !== null) {
            $binding['provider_migration_cutover'] = $this->providerMigrationCutover->toArray();
        }

        return $binding;
    }
}
