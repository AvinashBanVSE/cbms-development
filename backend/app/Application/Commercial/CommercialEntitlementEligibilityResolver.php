<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Resolves the currently supported commercial eligibility boundary from
 * published catalogue data and one subscription. It deliberately does not
 * calculate values, usage, overrides or permissions.
 */
final class CommercialEntitlementEligibilityResolver
{
    public function resolve(
        CanonicalIdentifier $subscription,
        string $entitlementReference,
        ?CarbonImmutable $at = null,
    ): CommercialEntitlementEligibility {
        if ($entitlementReference === '') {
            throw new InvalidArgumentException('Commercial entitlement reference is unavailable.');
        }
        $when = $at ?? CarbonImmutable::now();

        return DB::transaction(function () use ($subscription, $entitlementReference, $when): CommercialEntitlementEligibility {
            $scope = DB::table('commercial_subscriptions')->where('id', $subscription->value)
                ->first(['subject_reference', 'commercial_account_reference']);
            if ($scope === null) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                    null, $subscription, [], 'Subscription is unavailable.');
            }
            CommercialEntitlementScopeLock::acquire(
                $this->stringValue($this->rowValue($scope, 'subject_reference'), 'Subscription subject'),
                $this->stringValue($this->rowValue($scope, 'commercial_account_reference'), 'Commercial account'),
            );
            $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->lockForUpdate()->first();
            if ($row === null) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                    null, $subscription, [], 'Subscription is unavailable.');
            }
            $acceptedTerms = $this->assertAcceptedTermsIntegrity($row);
            $catalogue = $this->publishedEntitlement($entitlementReference);
            if ($catalogue === null) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                    null, $subscription, [], 'Entitlement catalogue is unavailable.');
            }
            [$entitlement, $entitlementVersion] = $catalogue;
            $state = CommercialSubscriptionState::tryFrom($this->stringValue($this->rowValue($row, 'state'), 'Subscription state'));
            if ($state === null) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                    $entitlement, $subscription, [], 'Subscription state is unavailable.');
            }
            if ($state === CommercialSubscriptionState::GracePeriod) {
                $untilValue = $this->rowValue($row, 'effective_until');
                $grace = CommercialGracePolicy::fromAcceptedTerms($acceptedTerms,
                    is_string($untilValue)
                        ? $this->dateValue($untilValue, 'Subscription effective end')->toDateTimeImmutable()
                        : null);
                if ($grace === null) {
                    return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                        $entitlement, $subscription, [], 'Accepted Grace terms are unavailable.');
                }
                if (! $grace->contains($when)) {
                    return $this->result($entitlementReference, CommercialEntitlementEligibilityState::NotApplicable,
                        $entitlement, $subscription, [], 'Grace period is outside its accepted effective window.');
                }
            } elseif (! $this->termContains($row, $when)) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::NotApplicable,
                    $entitlement, $subscription, ['catalogue:'.$entitlementVersion], 'Subscription term is not valid.');
            }
            if (in_array($state, [CommercialSubscriptionState::PendingActivation,
                CommercialSubscriptionState::Cancelled, CommercialSubscriptionState::Expired], true)) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::NotApplicable,
                    $entitlement, $subscription, ['catalogue:'.$entitlementVersion], 'Subscription state has no entitlement eligibility.');
            }
            if ($state === CommercialSubscriptionState::Suspended) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Restricted,
                    $entitlement, $subscription, ['catalogue:'.$entitlementVersion], 'Suspended subscription restrictions apply.');
            }

            $product = $this->publishedProduct($row);
            if ($product === null) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                    $entitlement, $subscription, ['catalogue:'.$entitlementVersion], 'Subscription product is unavailable.');
            }
            [$productDefinition, $productVersion, $productVersionId] = $product;
            if ($productDefinition->restrictionReferences !== []) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Restricted,
                    $entitlement, $subscription, ['catalogue:'.$entitlementVersion, 'product:'.$productVersion],
                    'Independent Product restriction evaluation is unavailable.');
            }
            if ($productDefinition->overrideReferences !== []) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Restricted,
                    $entitlement, $subscription, ['catalogue:'.$entitlementVersion, 'product:'.$productVersion],
                    'Authorized Product override evaluation is unavailable.');
            }
            $includedInProduct = in_array($entitlementReference, $productDefinition->entitlementReferences, true);
            if ($includedInProduct) {
                $bound = $this->publishedProductEntitlement($productVersionId, $entitlementReference);
                if ($bound === null) {
                    return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                        null, $subscription, ['product:'.$productVersion],
                        'Product Entitlement version binding is unavailable.');
                }
                [$entitlement, $entitlementVersion] = $bound;
            }
            $addonResolution = $includedInProduct ? null
                : $this->eligibleAddonSources($row, $productDefinition, $entitlementReference, $when);
            if ($addonResolution !== null && $addonResolution['conflict']) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Restricted,
                    null, $subscription, ['catalogue:'.$entitlementVersion, 'product:'.$productVersion,
                        ...$addonResolution['sources']],
                    'Purchased Add-on Entitlement version contracts conflict.');
            }
            $addonSources = $addonResolution['sources'] ?? [];
            if (! $includedInProduct && $addonSources !== []) {
                $addonEntitlement = $addonResolution['definition'];
                $addonEntitlementVersion = $addonResolution['version'];
                if ($addonEntitlement === null || $addonEntitlementVersion === null) {
                    return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                        null, $subscription, ['product:'.$productVersion, ...$addonSources],
                        'Purchased Add-on Entitlement version binding is unavailable.');
                }
                $entitlement = $addonEntitlement;
                $entitlementVersion = $addonEntitlementVersion;
            }
            if (! $includedInProduct && $addonSources === []) {
                return $this->result($entitlementReference, CommercialEntitlementEligibilityState::NotApplicable,
                    $entitlement, $subscription,
                    ['catalogue:'.$entitlementVersion, 'product:'.$productVersion],
                    'Entitlement is not included in the published product.');
            }
            $policyKey = match ($state) {
                CommercialSubscriptionState::Trial => 'trial_entitlement_references',
                CommercialSubscriptionState::GracePeriod => 'grace_entitlement_references',
                default => null,
            };
            if ($policyKey !== null) {
                $policy = CommercialSubscriptionEntitlementPolicy::references($acceptedTerms, $policyKey);
                if ($policy === null) {
                    return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Missing,
                        $entitlement, $subscription, ['catalogue:'.$entitlementVersion, 'product:'.$productVersion],
                        'Trial or Grace entitlement policy is unavailable.');
                }
                if (! in_array($entitlementReference, $policy, true)) {
                    return $this->result($entitlementReference, CommercialEntitlementEligibilityState::NotApplicable,
                        $entitlement, $subscription, ['catalogue:'.$entitlementVersion, 'product:'.$productVersion],
                        'Entitlement is excluded by accepted Trial or Grace terms.');
                }
            }

            return $this->result($entitlementReference, CommercialEntitlementEligibilityState::Effective,
                $entitlement, $subscription,
                array_values(array_unique(['catalogue:'.$entitlementVersion, 'product:'.$productVersion,
                    ...$addonSources])),
                $includedInProduct
                    ? 'Published product and current subscription are eligible.'
                    : 'A compatible, valid purchased Add-on and current subscription are eligible.');
        }, 3);
    }

    /** @return array{sources:list<string>,definition:?CommercialEntitlementDefinition,version:?int,conflict:bool} */
    private function eligibleAddonSources(
        object $subscription,
        CommercialProductDefinition $product,
        string $entitlementReference,
        CarbonImmutable $when,
    ): array {
        $family = CommercialSubscriptionFamily::from($this->stringValue(
            $this->rowValue($subscription, 'family'), 'Subscription family'));
        $subject = $this->stringValue($this->rowValue($subscription, 'subject_reference'), 'Subscription subject');
        $account = $this->stringValue($this->rowValue($subscription, 'commercial_account_reference'),
            'Subscription commercial account');
        $productReference = $this->stringValue($this->rowValue($subscription, 'product_reference'),
            'Subscription Product reference');
        $productVersion = $this->integerValue($this->rowValue($subscription, 'product_version'));
        $subscriptionLineage = $this->subscriptionLineage($subscription);
        $sources = [];
        $resolvedEntitlement = null;
        $resolvedEntitlementVersion = null;
        $conflict = false;
        /** @var array<string,array{version:int,quantity:int,maximum:int,stackable:bool}> $stacked */
        $stacked = [];

        foreach (DB::table('commercial_purchased_addons')->whereIn('base_subscription_id', $subscriptionLineage)
            ->where('subject_reference', $subject)->where('commercial_account_reference', $account)
            ->where('state', CommercialAddonState::Active->value)->where('effective_from', '<=', $when)
            ->where(static function (Builder $query) use ($when): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>', $when);
            })->orderBy('addon_reference')->orderBy('addon_version')->orderBy('id')->get() as $row) {
            $addon = $this->purchasedAddonDefinition($row);
            if (! in_array($addon->baseSubscription?->value, $subscriptionLineage, true)
                || ! in_array($addon->type->value, $product->allowedAddonTypes, true)) {
                continue;
            }
            $catalogue = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::AddonType->value)
                ->where('catalogues.stable_reference', $addon->addonReference)
                ->where('versions.version', $addon->addonVersion)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->first(['versions.definition']);
            if ($catalogue === null || ! is_string($catalogue->definition)) {
                throw new InvalidArgumentException('Purchased add-on catalogue definition is unavailable.');
            }
            try {
                $decoded = json_decode($catalogue->definition, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Purchased add-on catalogue definition is unavailable.',
                    previous: $exception);
            }
            if (! is_array($decoded)) {
                throw new InvalidArgumentException('Purchased add-on catalogue definition is unavailable.');
            }
            $definition = CommercialAddonDefinition::fromArray($this->mapValue($decoded,
                'Purchased add-on catalogue definition'));
            $quantity = $addon->quantity();
            $boundEntitlementVersion = $definition->entitlementVersion($entitlementReference);
            if ($boundEntitlementVersion === null) {
                continue;
            }
            $boundEntitlement = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Entitlement->value)
                ->where('catalogues.stable_reference', $entitlementReference)
                ->where('versions.version', $boundEntitlementVersion)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->value('versions.definition');
            if (! is_string($boundEntitlement)) {
                throw new InvalidArgumentException('Purchased add-on entitlement version is unavailable.');
            }
            try {
                $boundDecoded = json_decode($boundEntitlement, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Purchased add-on entitlement version is unavailable.',
                    previous: $exception);
            }
            if (! is_array($boundDecoded) || array_is_list($boundDecoded)) {
                throw new InvalidArgumentException('Purchased add-on entitlement version is unavailable.');
            }
            $boundDefinition = CommercialEntitlementDefinition::fromArray($this->mapValue($boundDecoded,
                'Purchased add-on entitlement version'));
            if ($definition->type !== $addon->type
                || ! $definition->appliesTo($family, $productReference, $productVersion)) {
                continue;
            }
            if ($resolvedEntitlement !== null && $resolvedEntitlement->toArray() !== $boundDefinition->toArray()) {
                $conflict = true;
            } else {
                $resolvedEntitlement = $boundDefinition;
                $resolvedEntitlementVersion = $boundEntitlementVersion;
            }
            if (! $definition->permitsQuantity($quantity)) {
                throw new InvalidArgumentException('Purchased add-on quantity is outside its published bounds.');
            }
            $priorStack = $stacked[$addon->addonReference] ?? null;
            if ($priorStack !== null && ($priorStack['version'] !== $addon->addonVersion
                || ! $priorStack['stackable'] || ! $definition->stackable
                || $quantity > $priorStack['maximum'] - $priorStack['quantity'])) {
                throw new InvalidArgumentException('Purchased add-on stack exceeds its published policy.');
            }
            $stacked[$addon->addonReference] = [
                'version' => $addon->addonVersion,
                'quantity' => ($priorStack['quantity'] ?? 0) + $quantity,
                'maximum' => $definition->maximumQuantity,
                'stackable' => $definition->stackable,
            ];
            $purchaseId = $this->stringValue($this->rowValue($row, 'id'), 'Purchased add-on identity');
            $sources[] = 'addon:'.$purchaseId.':'.$addon->addonReference.':'.$addon->addonVersion
                .':'.$quantity.':entitlement:'.$entitlementReference.':'.$boundEntitlementVersion;
        }

        return [
            'sources' => $sources,
            'definition' => $resolvedEntitlement,
            'version' => $resolvedEntitlementVersion,
            'conflict' => $conflict,
        ];
    }

    /** @return list<string> */
    private function subscriptionLineage(object $subscription): array
    {
        $subject = $this->stringValue($this->rowValue($subscription, 'subject_reference'), 'Subscription subject');
        $account = $this->stringValue($this->rowValue($subscription, 'commercial_account_reference'),
            'Subscription commercial account');
        $family = $this->stringValue($this->rowValue($subscription, 'family'), 'Subscription family');
        $ids = [];
        $seen = [];
        $cursor = $subscription;
        do {
            $id = $this->stringValue($this->rowValue($cursor, 'id'), 'Subscription identity');
            if (isset($seen[$id])) {
                throw new InvalidArgumentException('Commercial subscription replacement lineage is unavailable.');
            }
            $seen[$id] = true;
            $ids[] = $id;
            $parent = $this->rowValue($cursor, 'replaces_subscription_id');
            if ($parent === null) {
                break;
            }
            if (! is_string($parent) || $parent === '') {
                throw new InvalidArgumentException('Commercial subscription replacement lineage is unavailable.');
            }
            $cursor = DB::table('commercial_subscriptions')->where('id', $parent)->first();
            if ($cursor === null
                || $this->stringValue($this->rowValue($cursor, 'subject_reference'), 'Subscription subject') !== $subject
                || $this->stringValue($this->rowValue($cursor, 'commercial_account_reference'),
                    'Subscription commercial account') !== $account
                || $this->stringValue($this->rowValue($cursor, 'family'), 'Subscription family') !== $family) {
                throw new InvalidArgumentException('Commercial subscription replacement lineage is unavailable.');
            }
        } while (true);

        return $ids;
    }

    private function purchasedAddonDefinition(object $row): CommercialPurchasedAddonDefinition
    {
        $encoded = $this->stringValue($this->rowValue($row, 'accepted_terms'), 'Purchased add-on terms');
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Purchased add-on terms are unavailable.', previous: $exception);
        }
        $acceptedTerms = $this->mapValue($terms, 'Purchased add-on terms');
        $effectiveUntil = $this->rowValue($row, 'effective_until');
        $definition = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::from($this->stringValue($this->rowValue($row, 'addon_type'), 'Purchased add-on type')),
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Purchased add-on subject'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Purchased add-on account'),
            $this->stringValue($this->rowValue($row, 'addon_reference'), 'Purchased add-on reference'),
            $this->integerValue($this->rowValue($row, 'addon_version')),
            $this->stringValue($this->rowValue($row, 'idempotency_key'), 'Purchased add-on idempotency key'),
            CanonicalIdentifier::fromString($this->stringValue($this->rowValue($row, 'base_subscription_id'),
                'Purchased add-on base Subscription')),
            null,
            $acceptedTerms,
            $this->dateValue($this->rowValue($row, 'effective_from'), 'Purchased add-on effective start')->toDateTimeImmutable(),
            $effectiveUntil === null ? null
                : $this->dateValue($effectiveUntil, 'Purchased add-on effective end')->toDateTimeImmutable(),
        );
        $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
            'Purchased add-on terms fingerprint');
        if (! hash_equals($fingerprint, $definition->termsFingerprint())) {
            throw new InvalidArgumentException('Purchased add-on terms integrity check failed.');
        }

        return $definition;
    }

    /** @return array{CommercialEntitlementDefinition,int}|null */
    private function publishedEntitlement(string $reference): ?array
    {
        $definition = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Entitlement->value)
            ->where('catalogues.stable_reference', $reference)
            // New-sale eligibility does not revoke an entitlement in an accepted Product contract.
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->orderByDesc('versions.version')
            ->select(['versions.definition', 'versions.version'])
            ->first();
        if ($definition === null || ! is_string($definition->definition)) {
            return null;
        }
        try {
            $decoded = json_decode($definition->definition, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Entitlement catalogue is unavailable.', previous: $exception);
        }

        return [CommercialEntitlementDefinition::fromArray($this->mapValue($decoded,
            'Entitlement catalogue')), $this->integerValue($definition->version)];
    }

    /** @return array{CommercialProductDefinition,string,string}|null */
    private function publishedProduct(object $subscription): ?array
    {
        $definition = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $this->stringValue(
                $this->rowValue($subscription, 'product_reference'), 'Subscription product reference',
            ))
            // New-sale eligibility is independent of the accepted Product version
            // on an existing, effective subscription.
            ->where('versions.version', $this->integerValue($this->rowValue($subscription, 'product_version')))
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->select(['versions.id', 'versions.definition', 'versions.version'])
            ->first();
        if ($definition === null || ! is_string($definition->definition)) {
            return null;
        }
        try {
            $decoded = json_decode($definition->definition, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Subscription product is unavailable.', previous: $exception);
        }

        return [CommercialProductDefinition::fromArray($this->mapValue($decoded,
            'Subscription product')), (string) $this->integerValue($definition->version),
            $this->stringValue($definition->id, 'Subscription Product version identity')];
    }

    /** @return array{CommercialEntitlementDefinition,int}|null */
    private function publishedProductEntitlement(string $productVersionId, string $reference): ?array
    {
        $row = DB::table('commercial_product_entitlement_bindings as bindings')
            ->join('commercial_catalogues as catalogues', function (JoinClause $join): void {
                $join->on('catalogues.stable_reference', '=', 'bindings.entitlement_reference')
                    ->where('catalogues.record_type', '=', CommercialCatalogueRecordType::Entitlement->value);
            })
            ->join('commercial_catalogue_versions as versions', function (JoinClause $join): void {
                $join->on('versions.catalogue_id', '=', 'catalogues.id')
                    ->on('versions.version', '=', 'bindings.entitlement_version');
            })
            ->where('bindings.product_version_id', $productVersionId)
            ->where('bindings.entitlement_reference', $reference)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->first(['versions.definition', 'versions.version']);
        if ($row === null || ! is_string($row->definition)) {
            return null;
        }
        try {
            $decoded = json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Product Entitlement version is unavailable.', previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Product Entitlement version is unavailable.');
        }

        return [CommercialEntitlementDefinition::fromArray($this->mapValue($decoded,
            'Product Entitlement version')), $this->integerValue($row->version)];
    }

    private function termContains(object $row, CarbonImmutable $when): bool
    {
        $from = $this->dateValue($this->rowValue($row, 'effective_from'), 'Subscription effective start');
        $until = $this->rowValue($row, 'effective_until');

        return ! $when->lt($from)
            && ($until === null || $when->lt($this->dateValue($until, 'Subscription effective end')));
    }

    /** @return array<string,mixed> */
    private function assertAcceptedTermsIntegrity(object $row): array
    {
        $encoded = $this->stringValue($this->rowValue($row, 'accepted_terms'), 'Subscription accepted terms');
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Subscription accepted terms are unavailable.', previous: $exception);
        }
        $acceptedTerms = $this->mapValue($terms, 'Subscription accepted terms');
        $definition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::from($this->stringValue($this->rowValue($row, 'family'), 'Subscription family')),
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Subscription subject'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Subscription account'),
            $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product reference'),
            $this->integerValue($this->rowValue($row, 'product_version')),
            $acceptedTerms,
            $this->dateValue($this->rowValue($row, 'effective_from'), 'Subscription effective start'),
            $this->rowValue($row, 'effective_until') === null ? null
                : $this->dateValue($this->rowValue($row, 'effective_until'), 'Subscription effective end'),
        );
        $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
            'Subscription accepted terms fingerprint');
        if (! hash_equals($fingerprint, $definition->termsFingerprint())) {
            throw new InvalidArgumentException('Subscription accepted terms integrity check failed.');
        }

        return $acceptedTerms;
    }

    /** @param list<string> $sources */
    private function result(
        string $reference,
        CommercialEntitlementEligibilityState $state,
        ?CommercialEntitlementDefinition $definition,
        CanonicalIdentifier $subscription,
        array $sources,
        string $reason,
    ): CommercialEntitlementEligibility {
        return new CommercialEntitlementEligibility($reference, $state, $definition, $subscription, $sources, $reason);
    }

    private function dateValue(mixed $value, string $label): CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException($label.' is unavailable.', previous: $exception);
        }
    }

    private function rowValue(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }

    /** @return array<string,mixed> */
    private function mapValue(mixed $value, string $label): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException($label.' is unavailable.');
            }
            $result[$key] = $item;
        }

        return $result;
    }
}
