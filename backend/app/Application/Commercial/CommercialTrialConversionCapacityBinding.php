<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact Trial-to-paid terms and capacity evidence required before immediate activation. */
final readonly class CommercialTrialConversionCapacityBinding
{
    public function __construct(
        public CanonicalIdentifier $currentTrial,
        public int $currentRevision,
        public string $currentTermsFingerprint,
        public CommercialSubscriptionDefinition $replacement,
        public CommercialOfferSelection $selection,
        public CanonicalIdentifier $actor,
        public string $acceptanceReference,
        public string $capacityEvidenceReference,
    ) {
        if ($currentRevision < 1
            || preg_match('/^[a-f0-9]{64}$/D', $currentTermsFingerprint) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $acceptanceReference) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $capacityEvidenceReference) !== 1
            || $replacement->productReference !== $selection->price->productReference
            || $replacement->productVersion !== $selection->price->productVersion
            || $replacement->acceptedTerms !== $selection->snapshot()) {
            throw new InvalidArgumentException('Commercial Trial conversion capacity evidence is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'trial_subscription_id' => $this->currentTrial->value,
            'trial_revision' => $this->currentRevision,
            'trial_terms_fingerprint' => $this->currentTermsFingerprint,
            'replacement_family' => $this->replacement->family->value,
            'replacement_subject_reference' => $this->replacement->subjectReference,
            'replacement_commercial_account_reference' => $this->replacement->commercialAccountReference,
            'replacement_product_reference' => $this->replacement->productReference,
            'replacement_product_version' => $this->replacement->productVersion,
            'replacement_terms_fingerprint' => $this->replacement->termsFingerprint(),
            'replacement_effective_from' => CommercialInstant::encode($this->replacement->effectiveFrom),
            'replacement_effective_until' => $this->replacement->effectiveUntil === null
                ? null : CommercialInstant::encode($this->replacement->effectiveUntil),
            'replacement_offer' => $this->selection->snapshot(),
            'actor_reference' => $this->actor->value,
            'acceptance_reference' => $this->acceptanceReference,
            'capacity_evidence_reference' => $this->capacityEvidenceReference,
        ];
    }
}
