<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact source, target, offer and acceptance context for a provider migration scheduling decision. */
final readonly class CommercialSubscriptionProviderMigrationAcceptanceBinding
{
    public function __construct(
        public CanonicalIdentifier $sourceSubscription,
        public int $sourceRevision,
        public string $sourceCommercialAccountReference,
        public string $sourceTermsFingerprint,
        public CommercialSubscriptionDefinition $replacement,
        public CommercialOfferSelection $selection,
        public CanonicalIdentifier $actor,
        public string $acceptanceReference,
    ) {
        if ($sourceRevision < 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $sourceCommercialAccountReference) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $sourceTermsFingerprint) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $acceptanceReference) !== 1) {
            throw new InvalidArgumentException('Commercial provider migration acceptance is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'source_subscription_id' => $this->sourceSubscription->value,
            'source_revision' => $this->sourceRevision,
            'source_commercial_account_reference' => $this->sourceCommercialAccountReference,
            'source_terms_fingerprint' => $this->sourceTermsFingerprint,
            'target_commercial_account_reference' => $this->replacement->commercialAccountReference,
            'target_product_reference' => $this->replacement->productReference,
            'target_product_version' => $this->replacement->productVersion,
            'target_terms_fingerprint' => $this->replacement->termsFingerprint(),
            'offer' => $this->selection->snapshot(),
            'effective_from' => CommercialInstant::encode($this->replacement->effectiveFrom),
            'effective_until' => $this->replacement->effectiveUntil === null
                ? null : CommercialInstant::encode($this->replacement->effectiveUntil),
            'actor_reference' => $this->actor->value,
            'acceptance_reference' => $this->acceptanceReference,
        ];
    }
}
