<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact Trial and replacement terms presented to the acceptance evidence owner. */
final readonly class CommercialTrialConversionAcceptanceBinding
{
    public function __construct(
        public CanonicalIdentifier $currentTrial,
        public int $currentRevision,
        public string $currentTermsFingerprint,
        public CommercialSubscriptionDefinition $replacement,
        public CommercialOfferSelection $selection,
        public CanonicalIdentifier $actor,
        public string $acceptanceReference,
    ) {
        if ($currentRevision < 1 || preg_match('/^[a-f0-9]{64}$/D', $currentTermsFingerprint) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $acceptanceReference) !== 1) {
            throw new InvalidArgumentException('Commercial Trial conversion acceptance is unavailable.');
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
            'replacement_accepted_terms' => $this->selection->snapshot(),
            'replacement_effective_from' => CommercialInstant::encode($this->replacement->effectiveFrom),
            'replacement_effective_until' => $this->replacement->effectiveUntil === null
                ? null : CommercialInstant::encode($this->replacement->effectiveUntil),
            'actor_reference' => $this->actor->value,
            'acceptance_reference' => $this->acceptanceReference,
        ];
    }
}
