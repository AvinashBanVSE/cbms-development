<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Authorizes one accepted base replacement cutover against its exact source and Order. */
final readonly class CommercialSubscriptionReplacementCutoverBinding
{
    public function __construct(
        public CanonicalIdentifier $sourceSubscription,
        public int $sourceRevision,
        public string $sourceTermsFingerprint,
        public string $orderTermsFingerprint,
        public CommercialSubscriptionChangeType $changeType,
    ) {
        if ($sourceRevision < 1
            || preg_match('/^[a-f0-9]{64}$/D', $sourceTermsFingerprint) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $orderTermsFingerprint) !== 1
            || ! in_array($changeType, [CommercialSubscriptionChangeType::Upgrade,
                CommercialSubscriptionChangeType::Downgrade], true)) {
            throw new InvalidArgumentException('Commercial subscription replacement cutover is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'source_subscription_id' => $this->sourceSubscription->value,
            'source_revision' => $this->sourceRevision,
            'source_terms_fingerprint' => $this->sourceTermsFingerprint,
            'order_terms_fingerprint' => $this->orderTermsFingerprint,
            'change_type' => $this->changeType->value,
        ];
    }
}
