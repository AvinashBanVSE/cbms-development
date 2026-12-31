<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Ensures accepted Trial entitlements remain within the published product contract. */
final readonly class CommercialTrialEntitlementValidator
{
    /** @param array<array-key,mixed> $acceptedTerms */
    public function assertEligible(array $acceptedTerms, CommercialProductDefinition $product): void
    {
        $references = CommercialSubscriptionEntitlementPolicy::requireReferences(
            $acceptedTerms,
            'trial_entitlement_references',
        );
        if (count($references) !== count(array_unique($references))) {
            throw new InvalidArgumentException('Commercial Trial entitlement selection is unavailable.');
        }
        foreach ($references as $reference) {
            if (! in_array($reference, $product->entitlementReferences, true)) {
                throw new InvalidArgumentException('Commercial Trial entitlement is not included in the published product.');
            }
            $encoded = DB::table('commercial_catalogue_versions as versions')
                ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Entitlement->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->orderByDesc('versions.version')
                ->value('versions.definition');
            if (! is_string($encoded)) {
                throw new InvalidArgumentException('Commercial Trial entitlement is unavailable.');
            }
            try {
                $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Commercial Trial entitlement is unavailable.', previous: $exception);
            }
            if (! is_array($decoded)) {
                throw new InvalidArgumentException('Commercial Trial entitlement is unavailable.');
            }
            CommercialEntitlementDefinition::fromArray($decoded);
        }
    }
}
