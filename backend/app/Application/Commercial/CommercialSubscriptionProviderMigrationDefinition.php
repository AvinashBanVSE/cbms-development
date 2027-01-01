<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Binds separately accepted target terms to one exact source subscription for scheduled provider migration. */
final readonly class CommercialSubscriptionProviderMigrationDefinition
{
    /** @param list<CommercialCapacityVersionBinding>|null $capacityBindings */
    public function __construct(
        public CanonicalIdentifier $sourceSubscription,
        public int $expectedRevision,
        public CommercialSubscriptionDefinition $replacement,
        public CommercialOfferSelection $selection,
        public string $acceptanceReference,
        public ?array $capacityBindings = null,
    ) {
        if ($expectedRevision < 1
            || $replacement->commercialAccountReference === ''
            || $replacement->productReference !== $selection->price->productReference
            || $replacement->productVersion !== $selection->price->productVersion
            || $replacement->acceptedTerms !== $selection->snapshot()
            || $replacement->effectiveFrom < $selection->price->validFrom
            || $replacement->effectiveFrom >= $selection->price->validUntil
            || $replacement->effectiveFrom < $selection->agreement->effectiveFrom
            || ($selection->agreement->effectiveUntil !== null
                && $replacement->effectiveFrom >= $selection->agreement->effectiveUntil)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $acceptanceReference) !== 1) {
            throw new InvalidArgumentException('Commercial provider migration terms are unavailable.');
        }
    }
}
