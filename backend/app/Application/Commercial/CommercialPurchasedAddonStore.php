<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Persists purchased add-on terms and the authoritative five-state lifecycle.
 * It intentionally does not resolve effective entitlements or perform billing.
 */
final readonly class CommercialPurchasedAddonStore
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function createPending(
        CommercialPurchasedAddonDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();

            $this->lockIdempotency($definition);
            $this->lockEntitlementScope($definition);
            $this->lockIdentity($definition);
            $existing = DB::table('commercial_purchased_addons')
                ->where('subject_reference', $definition->subjectReference)
                ->where('commercial_account_reference', $definition->commercialAccountReference)
                ->where('idempotency_key', $definition->idempotencyKey)
                ->lockForUpdate()->first();
            if ($existing !== null) {
                $definition = $this->withPublishedCapacityTerms($definition,
                    $this->publishedAddonVersion($definition), allowHistoricalReplay: true);
                if ($this->rowValue($existing, 'replaces_addon_id') !== null
                    || ! $this->definitionMatches($existing, $definition)) {
                    throw new InvalidArgumentException('Purchased add-on idempotency key conflicts.');
                }
                $existingId = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Purchased add-on identity'));
                $snapshot = $this->rowSnapshot($existing,
                    CommercialAddonState::from($this->stringValue($this->rowValue($existing, 'state'),
                        'Purchased add-on state')),
                    $this->integerValue($this->rowValue($existing, 'revision')));
                $snapshot['replay'] = true;
                $this->authority->verify('commercial_purchased_addons.create', $actor, [], $snapshot, $reason);

                return $existingId;
            }

            $this->assertCommercialAccount($definition->commercialAccountReference);
            $addonDefinition = $this->assertActivePublishedAddon($definition);
            $definition = $this->withPublishedCapacityTerms($definition, $addonDefinition);
            $this->assertBaseSubscriptionBinding($definition, false);
            $this->assertNoDuplicateBooleanEntitlement($definition, $addonDefinition);
            $id = CanonicalIdentifier::generate();
            $snapshot = $this->definitionSnapshot($id->value, $definition, CommercialAddonState::PendingActivation, 1);
            $this->authority->verify('commercial_purchased_addons.create', $actor, [], $snapshot, $reason);
            DB::table('commercial_purchased_addons')->insert([
                'id' => $id->value,
                'base_subscription_id' => $definition->baseSubscription?->value,
                'independent_service_reference' => $definition->independentServiceReference,
                'addon_type' => $definition->type->value,
                'subject_reference' => $definition->subjectReference,
                'commercial_account_reference' => $definition->commercialAccountReference,
                'addon_reference' => $definition->addonReference,
                'addon_version' => $definition->addonVersion,
                'idempotency_key' => $definition->idempotencyKey,
                'accepted_terms' => $definition->canonicalTerms(),
                'accepted_terms_fingerprint' => $definition->termsFingerprint(),
                'effective_from' => $definition->effectiveFrom,
                'effective_until' => $definition->effectiveUntil,
                'replaces_addon_id' => null,
                'state' => CommercialAddonState::PendingActivation->value,
                'revision' => 1,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->history($id->value, 1, null, CommercialAddonState::PendingActivation, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function scheduleRenewal(
        CommercialPurchasedAddonRenewalDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $replacement = $definition->replacement;
            $this->lockIdempotency($replacement);
            $this->lockEntitlementScope($replacement);
            $this->lockIdentity($replacement);
            $current = DB::table('commercial_purchased_addons')->where('id', $definition->currentAddon->value)
                ->lockForUpdate()->first();
            if ($current === null
                || $this->stringValue($this->rowValue($current, 'addon_type'), 'Purchased add-on type')
                    !== $replacement->type->value
                || $this->stringValue($this->rowValue($current, 'subject_reference'), 'Purchased add-on subject')
                    !== $replacement->subjectReference
                || $this->stringValue($this->rowValue($current, 'commercial_account_reference'), 'Commercial account')
                    !== $replacement->commercialAccountReference
                || $this->stringValue($this->rowValue($current, 'addon_reference'), 'Purchased add-on reference')
                    !== $replacement->addonReference) {
                throw new InvalidArgumentException('Purchased add-on is unavailable for renewal.');
            }
            $replacement = $this->withPublishedCapacityTerms($replacement,
                $this->publishedAddonVersion($replacement), allowHistoricalReplay: true);
            $this->definitionFromRow($current);
            $existingByKey = DB::table('commercial_purchased_addons')
                ->where('subject_reference', $replacement->subjectReference)
                ->where('commercial_account_reference', $replacement->commercialAccountReference)
                ->where('idempotency_key', $replacement->idempotencyKey)
                ->lockForUpdate()->first();
            if ($existingByKey !== null
                && ($this->rowValue($existingByKey, 'replaces_addon_id') !== $definition->currentAddon->value
                    || ! $this->definitionMatches($existingByKey, $replacement))) {
                throw new InvalidArgumentException('Purchased add-on renewal idempotency key conflicts.');
            }
            $existingRenewal = DB::table('commercial_purchased_addons')
                ->where('replaces_addon_id', $definition->currentAddon->value)
                ->lockForUpdate()->first();
            if ($existingRenewal !== null) {
                if (! $this->definitionMatches($existingRenewal, $replacement)) {
                    throw new InvalidArgumentException('Purchased add-on renewal idempotency key conflicts.');
                }
                $renewal = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existingRenewal, 'id'),
                    'Purchased add-on renewal identity'));
                $this->authority->verify('commercial_purchased_addons.renew', $actor, [
                    'addon_id' => $definition->currentAddon->value,
                    'state' => $this->stringValue($this->rowValue($current, 'state'), 'Purchased add-on state'),
                ], $this->definitionSnapshot($renewal->value, $replacement,
                    CommercialAddonState::from($this->stringValue($this->rowValue($existingRenewal, 'state'),
                        'Purchased add-on renewal state')),
                    $this->integerValue($this->rowValue($existingRenewal, 'revision')),
                    $definition->currentAddon->value), $reason);

                return $renewal;
            }
            if (! in_array($this->stringValue($this->rowValue($current, 'state'), 'Purchased add-on state'),
                [CommercialAddonState::Active->value, CommercialAddonState::Suspended->value], true)) {
                throw new InvalidArgumentException('Purchased add-on is unavailable for renewal.');
            }
            $currentUntil = $this->rowValue($current, 'effective_until');
            if (! is_string($currentUntil)
                || $replacement->effectiveFrom < CarbonImmutable::parse($currentUntil)->toDateTimeImmutable()) {
                throw new InvalidArgumentException('Purchased add-on renewal would overlap the current term.');
            }
            $this->assertRenewalBinding($current, $replacement);
            $addonDefinition = $this->assertActivePublishedAddon($replacement);
            $replacement = $this->withPublishedCapacityTerms($replacement, $addonDefinition);
            $this->assertBaseSubscriptionBinding($replacement, false);
            $this->assertNoDuplicateBooleanEntitlement($replacement, $addonDefinition);
            $id = CanonicalIdentifier::generate();
            $snapshot = $this->definitionSnapshot($id->value, $replacement, CommercialAddonState::PendingActivation, 1,
                $definition->currentAddon->value);
            $this->authority->verify('commercial_purchased_addons.renew', $actor, [
                'addon_id' => $definition->currentAddon->value,
                'state' => $this->stringValue($this->rowValue($current, 'state'), 'Purchased add-on state'),
            ], $snapshot, $reason);
            DB::table('commercial_purchased_addons')->insert([
                'id' => $id->value,
                'base_subscription_id' => $replacement->baseSubscription?->value,
                'independent_service_reference' => $replacement->independentServiceReference,
                'addon_type' => $replacement->type->value,
                'subject_reference' => $replacement->subjectReference,
                'commercial_account_reference' => $replacement->commercialAccountReference,
                'addon_reference' => $replacement->addonReference,
                'addon_version' => $replacement->addonVersion,
                'idempotency_key' => $replacement->idempotencyKey,
                'accepted_terms' => $replacement->canonicalTerms(),
                'accepted_terms_fingerprint' => $replacement->termsFingerprint(),
                'effective_from' => $replacement->effectiveFrom,
                'effective_until' => $replacement->effectiveUntil,
                'replaces_addon_id' => $definition->currentAddon->value,
                'state' => CommercialAddonState::PendingActivation->value,
                'revision' => 1,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->history($id->value, 1, null, CommercialAddonState::PendingActivation, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function transition(
        CanonicalIdentifier $addon,
        int $expectedRevision,
        CommercialAddonState $target,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($addon, $expectedRevision, $target, $actor, $reason): int {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $scope = DB::table('commercial_purchased_addons')->where('id', $addon->value)
                ->first(['subject_reference', 'commercial_account_reference']);
            if ($scope === null) {
                throw new InvalidArgumentException('Purchased add-on is unavailable for transition.');
            }
            CommercialEntitlementScopeLock::acquire(
                $this->stringValue($this->rowValue($scope, 'subject_reference'), 'Purchased add-on subject'),
                $this->stringValue($this->rowValue($scope, 'commercial_account_reference'), 'Commercial account'),
            );
            $row = DB::table('commercial_purchased_addons')->where('id', $addon->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Purchased add-on is unavailable for transition.');
            }
            // Every lifecycle mutation is bound to the same immutable accepted
            // terms, including suspension and cancellation paths.
            $definition = $this->definitionFromRow($row);
            $revision = $this->integerValue($this->rowValue($row, 'revision'));
            $from = CommercialAddonState::from($this->stringValue($this->rowValue($row, 'state'), 'Purchased add-on state'));
            $id = $this->stringValue($this->rowValue($row, 'id'), 'Purchased add-on identity');
            if ($revision === $expectedRevision + 1 && $from === $target) {
                $history = DB::table('commercial_purchased_addon_history')->where('addon_id', $id)
                    ->where('revision', $revision)->where('to_state', $target->value)
                    ->where('actor_reference', $actor->value)->where('reason', $reason)->first(['from_state']);
                if ($history !== null && is_string($history->from_state)
                    && CommercialAddonState::tryFrom($history->from_state) !== null) {
                    $snapshot = $this->rowSnapshot($row, $target, $revision);
                    $snapshot['replay'] = true;
                    $this->authority->verify('commercial_purchased_addons.transition', $actor,
                        ['addon_id' => $id, 'state' => $history->from_state, 'revision' => $expectedRevision],
                        $snapshot, $reason);

                    return $revision;
                }
            }
            if ($revision !== $expectedRevision) {
                throw new InvalidArgumentException('Purchased add-on is unavailable for transition.');
            }
            if (! $from->allowsTransitionTo($target)) {
                throw new InvalidArgumentException('Purchased add-on transition is unavailable.');
            }
            if ($target === CommercialAddonState::Cancelled && $from !== CommercialAddonState::PendingActivation) {
                $until = $this->rowValue($row, 'effective_until');
                if (! is_string($until) || CarbonImmutable::now()->lt(CarbonImmutable::parse($until))) {
                    throw new InvalidArgumentException('Purchased add-on cancellation is unavailable before term end.');
                }
            }
            if ($target === CommercialAddonState::Active) {
                $now = CarbonImmutable::now();
                if ($now < $definition->effectiveFrom
                    || ($definition->effectiveUntil !== null && $now >= $definition->effectiveUntil)) {
                    throw new InvalidArgumentException('Purchased add-on term is not currently valid.');
                }
                $this->assertBaseSubscriptionBinding($definition, true);
            }
            if ($target === CommercialAddonState::Expired) {
                $until = $this->rowValue($row, 'effective_until');
                if (! is_string($until) || CarbonImmutable::now()->lt(CarbonImmutable::parse($until))) {
                    throw new InvalidArgumentException('Purchased add-on validity has not expired.');
                }
            }
            $next = $expectedRevision + 1;
            $after = $this->rowSnapshot($row, $target, $next);
            $before = $this->rowSnapshot($row, $from, $expectedRevision);
            $this->authority->verify('commercial_purchased_addons.transition', $actor, $before, $after, $reason);
            DB::table('commercial_purchased_addons')->where('id', $id)->update([
                'state' => $target->value,
                'revision' => $next,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'updated_at' => now(),
            ]);
            $this->history($id, $next, $from, $target, $actor, $reason, $after);

            return $next;
        }, 3);
    }

    /** @return array<string,mixed> */
    public function snapshot(CanonicalIdentifier $addon): array
    {
        $row = DB::table('commercial_purchased_addons')->where('id', $addon->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Purchased add-on is unavailable.');
        }
        $this->definitionFromRow($row);

        return $this->rowSnapshot($row,
            CommercialAddonState::from($this->stringValue($this->rowValue($row, 'state'), 'Purchased add-on state')),
            $this->integerValue($this->rowValue($row, 'revision')),
        );
    }

    private function assertActivePublishedAddon(CommercialPurchasedAddonDefinition $definition): CommercialAddonDefinition
    {
        $row = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::AddonType->value)
            ->where('catalogues.stable_reference', $definition->addonReference)
            ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
            ->where('versions.version', $definition->addonVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->first(['versions.definition']);
        if ($row === null || ! is_string($row->definition)) {
            throw new InvalidArgumentException('Purchased add-on catalogue definition is not eligible.');
        }
        try {
            $decoded = json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new InvalidArgumentException('Commercial add-on definition is unavailable.');
            }
            $addon = CommercialAddonDefinition::fromArray($this->mapValue($decoded,
                'Commercial add-on definition'));
        } catch (JsonException|InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Purchased add-on catalogue definition is not eligible.', previous: $exception);
        }
        if ($addon->type !== $definition->type) {
            throw new InvalidArgumentException('Purchased add-on catalogue definition is not eligible.');
        }
        if (! $addon->permitsQuantity($definition->quantity())) {
            throw new InvalidArgumentException('Purchased add-on quantity is outside its accepted catalogue bounds.');
        }
        if ($definition->baseSubscription === null) {
            if (! $addon->independentServiceEligible || $addon->type !== CommercialAddonType::Service) {
                throw new InvalidArgumentException('Purchased add-on independent service is not eligible.');
            }

            return $addon;
        }
        $subscription = DB::table('commercial_subscriptions')->where('id', $definition->baseSubscription->value)
            ->first(['family', 'product_reference', 'product_version']);
        if ($subscription === null) {
            throw new InvalidArgumentException('Purchased add-on Product compatibility is unavailable.');
        }
        try {
            $family = CommercialSubscriptionFamily::from($this->stringValue(
                $this->rowValue($subscription, 'family'), 'Commercial subscription family'));
        } catch (\ValueError $exception) {
            throw new InvalidArgumentException('Purchased add-on Product compatibility is unavailable.', previous: $exception);
        }
        if (! $addon->appliesTo($family,
            $this->stringValue($this->rowValue($subscription, 'product_reference'), 'Commercial subscription Product'),
            $this->integerValue($this->rowValue($subscription, 'product_version')))) {
            throw new InvalidArgumentException('Purchased add-on is incompatible with the base Product version.');
        }

        return $addon;
    }

    /** Read the immutable exact version for idempotent replay without requiring current sale eligibility. */
    private function publishedAddonVersion(CommercialPurchasedAddonDefinition $definition): CommercialAddonDefinition
    {
        $encoded = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::AddonType->value)
            ->where('catalogues.stable_reference', $definition->addonReference)
            ->where('versions.version', $definition->addonVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->sharedLock()->value('versions.definition');
        if (! is_string($encoded)) {
            throw new InvalidArgumentException('Purchased add-on published version is unavailable.');
        }
        try {
            $value = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($value)) {
                throw new InvalidArgumentException('Commercial add-on definition is unavailable.');
            }

            return CommercialAddonDefinition::fromArray($this->mapValue($value, 'Commercial add-on definition'));
        } catch (JsonException|InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Purchased add-on published version is unavailable.', previous: $exception);
        }
    }

    /** Pin published per-unit capacity terms into the immutable accepted contract. */
    private function withPublishedCapacityTerms(
        CommercialPurchasedAddonDefinition $definition,
        CommercialAddonDefinition $addon,
        bool $allowHistoricalReplay = false,
    ): CommercialPurchasedAddonDefinition {
        if ($addon->capacityContributions === []) {
            // Historical published versions remain readable without invented values.
            if (! $allowHistoricalReplay && array_key_exists('capacity_contributions', $definition->acceptedTerms)) {
                throw new InvalidArgumentException('Accepted Add-on capacity terms have no published contribution.');
            }

            return $definition;
        }
        $terms = $definition->acceptedTerms;
        $snapshot = array_map(static fn (CommercialAddonCapacityContribution $contribution): array => $contribution->toArray(), $addon->capacityContributions);
        if (isset($terms['capacity_contributions']) && $terms['capacity_contributions'] !== $snapshot) {
            throw new InvalidArgumentException('Accepted Add-on capacity terms do not match the published version.');
        }
        $terms['capacity_contributions'] = $snapshot;

        return new CommercialPurchasedAddonDefinition(
            $definition->type,
            $definition->subjectReference,
            $definition->commercialAccountReference,
            $definition->addonReference,
            $definition->addonVersion,
            $definition->idempotencyKey,
            $definition->baseSubscription,
            $definition->independentServiceReference,
            $terms,
            $definition->effectiveFrom,
            $definition->effectiveUntil,
        );
    }

    private function assertNoDuplicateBooleanEntitlement(
        CommercialPurchasedAddonDefinition $definition,
        CommercialAddonDefinition $addon,
    ): void {
        $references = $this->booleanEntitlementReferences($addon);
        if ($references !== [] && $definition->baseSubscription !== null) {
            $subscription = DB::table('commercial_subscriptions')->where('id', $definition->baseSubscription->value)
                ->first(['product_reference', 'product_version']);
            if ($subscription === null) {
                throw new InvalidArgumentException('Purchased add-on Product compatibility is unavailable.');
            }
            $productDefinition = DB::table('commercial_catalogue_versions as versions')
                ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
                ->where('catalogues.stable_reference', $this->stringValue(
                    $this->rowValue($subscription, 'product_reference'), 'Commercial subscription Product'))
                ->where('versions.version', $this->integerValue($this->rowValue($subscription, 'product_version')))
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->value('versions.definition');
            if (! is_string($productDefinition)) {
                throw new InvalidArgumentException('Purchased add-on Product compatibility is unavailable.');
            }
            try {
                $decodedProduct = json_decode($productDefinition, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($decodedProduct)) {
                    throw new InvalidArgumentException('Commercial Product definition is unavailable.');
                }
                $product = CommercialProductDefinition::fromArray($this->mapValue($decodedProduct,
                    'Commercial Product definition'));
            } catch (JsonException|InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Purchased add-on Product compatibility is unavailable.', previous: $exception);
            }
            if (array_intersect($references, $product->entitlementReferences) !== []) {
                throw new InvalidArgumentException('Purchased add-on duplicates a Boolean entitlement included in its base Product.');
            }
        }

        $overlapping = DB::table('commercial_purchased_addons')
            ->where('subject_reference', $definition->subjectReference)
            ->where('commercial_account_reference', $definition->commercialAccountReference)
            ->whereIn('state', [CommercialAddonState::PendingActivation->value, CommercialAddonState::Active->value,
                CommercialAddonState::Suspended->value]);
        if ($definition->effectiveUntil !== null) {
            $overlapping->where('effective_from', '<', $definition->effectiveUntil);
        }
        $overlapping->where(static function (Builder $query) use ($definition): void {
            $query->whereNull('effective_until')->orWhere('effective_until', '>', $definition->effectiveFrom);
        });
        $existingAddons = $overlapping->get();
        $stackedQuantity = $definition->quantity();
        foreach ($existingAddons as $row) {
            $existingDefinition = $this->definitionFromRow($row);
            $encodedAddon = DB::table('commercial_catalogue_versions as versions')
                ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::AddonType->value)
                ->where('catalogues.stable_reference', $this->stringValue(
                    $this->rowValue($row, 'addon_reference'), 'Purchased add-on reference'))
                ->where('versions.version', $this->integerValue($this->rowValue($row, 'addon_version')))
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->value('versions.definition');
            if (! is_string($encodedAddon)) {
                throw new InvalidArgumentException('Purchased add-on catalogue definition is unavailable.');
            }
            try {
                $decodedAddon = json_decode($encodedAddon, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($decodedAddon)) {
                    throw new InvalidArgumentException('Commercial add-on definition is unavailable.');
                }
                $existingAddon = CommercialAddonDefinition::fromArray($this->mapValue($decodedAddon,
                    'Commercial add-on definition'));
            } catch (JsonException|InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Purchased add-on catalogue definition is unavailable.', previous: $exception);
            }
            $existingReference = $this->stringValue($this->rowValue($row, 'addon_reference'),
                'Purchased add-on reference');
            $existingVersion = $this->integerValue($this->rowValue($row, 'addon_version'));
            if ($existingReference === $definition->addonReference) {
                if ($existingVersion !== $definition->addonVersion) {
                    throw new InvalidArgumentException('Purchased add-on versions cannot overlap.');
                }
                if (! $addon->stackable || ! $existingAddon->stackable) {
                    throw new InvalidArgumentException('Purchased add-on catalogue definition does not permit stacking.');
                }
                if (! $existingAddon->permitsQuantity($existingDefinition->quantity())) {
                    throw new InvalidArgumentException('Existing purchased add-on quantity is outside its catalogue bounds.');
                }
                $existingQuantity = $existingDefinition->quantity();
                if ($existingQuantity > $addon->maximumQuantity - $stackedQuantity) {
                    throw new InvalidArgumentException('Stacked purchased add-on quantity exceeds its catalogue maximum.');
                }
                $stackedQuantity += $existingQuantity;

                continue;
            }
            if ($references !== [] && array_intersect($references,
                $this->booleanEntitlementReferences($existingAddon)) !== []) {
                throw new InvalidArgumentException('Purchased add-on duplicates an overlapping Boolean entitlement grant.');
            }
        }
    }

    /** @return list<string> */
    private function booleanEntitlementReferences(CommercialAddonDefinition $addon): array
    {
        $references = [];
        foreach ($addon->entitlementBindings as $binding) {
            $encoded = DB::table('commercial_catalogue_versions as versions')
                ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Entitlement->value)
                ->where('catalogues.stable_reference', $binding['entitlement_reference'])
                ->where('versions.version', $binding['entitlement_version'])
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->value('versions.definition');
            if (! is_string($encoded)) {
                throw new InvalidArgumentException('Purchased add-on entitlement binding is unavailable.');
            }
            try {
                $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($decoded)) {
                    throw new InvalidArgumentException('Commercial entitlement definition is unavailable.');
                }
                $entitlement = CommercialEntitlementDefinition::fromArray($this->mapValue($decoded,
                    'Commercial entitlement definition'));
            } catch (JsonException|InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Purchased add-on entitlement binding is unavailable.', previous: $exception);
            }
            if ($entitlement->valueType === 'boolean') {
                $references[] = $binding['entitlement_reference'];
            }
        }

        return array_values(array_unique($references));
    }

    private function assertCommercialAccount(string $reference): void
    {
        if (! DB::table('commercial_accounts')->where('stable_reference', $reference)->exists()) {
            throw new InvalidArgumentException('Commercial account is unavailable.');
        }
    }

    private function assertBaseSubscriptionBinding(
        CommercialPurchasedAddonDefinition $definition,
        bool $activation,
    ): void {
        if ($definition->baseSubscription === null) {
            return;
        }
        $query = DB::table('commercial_subscriptions')->where('id', $definition->baseSubscription->value);
        if ($activation) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if ($row === null
            || $this->stringValue($this->rowValue($row, 'subject_reference'), 'Subscription subject') !== $definition->subjectReference
            || $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account')
                !== $definition->commercialAccountReference) {
            throw new InvalidArgumentException('Purchased add-on base subscription binding is unavailable.');
        }
        $this->assertSubscriptionTermsIntegrity($row);
        $state = CommercialSubscriptionState::from(
            $this->stringValue($this->rowValue($row, 'state'), 'Subscription state'),
        );
        $allowed = $activation
            ? [CommercialSubscriptionState::Trial, CommercialSubscriptionState::Active, CommercialSubscriptionState::GracePeriod]
            : [CommercialSubscriptionState::PendingActivation, CommercialSubscriptionState::Trial,
                CommercialSubscriptionState::Active, CommercialSubscriptionState::GracePeriod,
                CommercialSubscriptionState::Suspended];
        if (! in_array($state, $allowed, true)) {
            throw new InvalidArgumentException('Purchased add-on base subscription is not eligible.');
        }
        if ($activation) {
            $now = CarbonImmutable::now();
            $start = $this->stringValue($this->rowValue($row, 'effective_from'), 'Base subscription start');
            $end = $this->rowValue($row, 'effective_until');
            if ($now->lt(CarbonImmutable::parse($start))
                || ($end !== null && $now->gte(CarbonImmutable::parse($this->stringValue($end, 'Base subscription end'))))) {
                throw new InvalidArgumentException('Purchased add-on base term is not currently valid.');
            }
        }
        $this->assertProductCompatibility($row, $definition->type);
    }

    private function assertSubscriptionTermsIntegrity(object $row): void
    {
        $encoded = $this->stringValue($this->rowValue($row, 'accepted_terms'), 'Subscription accepted terms');
        $terms = $this->decodeTerms($encoded);
        $effectiveUntil = $this->rowValue($row, 'effective_until');
        $definition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::from($this->stringValue($this->rowValue($row, 'family'), 'Subscription family')),
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Subscription subject'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account'),
            $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product'),
            $this->integerValue($this->rowValue($row, 'product_version')),
            $terms,
            new \DateTimeImmutable($this->stringValue($this->rowValue($row, 'effective_from'), 'Subscription start')),
            $effectiveUntil === null ? null : new \DateTimeImmutable($this->stringValue($effectiveUntil, 'Subscription end')),
        );
        $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
            'Subscription accepted terms fingerprint');
        if (! hash_equals($fingerprint, $definition->termsFingerprint())) {
            throw new InvalidArgumentException('Subscription accepted terms integrity check failed.');
        }
    }

    private function assertRenewalBinding(object $current, CommercialPurchasedAddonDefinition $replacement): void
    {
        $currentBase = $this->rowValue($current, 'base_subscription_id');
        $currentIndependent = $this->rowValue($current, 'independent_service_reference');
        if (($currentBase === null) !== ($replacement->baseSubscription === null)
            || ($currentIndependent === null) !== ($replacement->independentServiceReference === null)) {
            throw new InvalidArgumentException('Purchased add-on renewal binding is unavailable.');
        }
        if (is_string($currentBase) && $replacement->baseSubscription !== null
            && $currentBase !== $replacement->baseSubscription->value
            && ! $this->isSubscriptionRenewalDescendant($replacement->baseSubscription->value, $currentBase)) {
            throw new InvalidArgumentException('Purchased add-on renewal binding is unavailable.');
        }
        if ($currentIndependent !== null && $currentIndependent !== $replacement->independentServiceReference) {
            throw new InvalidArgumentException('Purchased add-on renewal binding is unavailable.');
        }
    }

    private function definitionMatches(object $row, CommercialPurchasedAddonDefinition $expected): bool
    {
        $existing = $this->definitionFromRow($row);

        return $existing->type === $expected->type
            && $existing->subjectReference === $expected->subjectReference
            && $existing->commercialAccountReference === $expected->commercialAccountReference
            && $existing->addonReference === $expected->addonReference
            && $existing->addonVersion === $expected->addonVersion
            && $existing->idempotencyKey === $expected->idempotencyKey
            && $existing->baseSubscription?->value === $expected->baseSubscription?->value
            && $existing->independentServiceReference === $expected->independentServiceReference
            && $existing->termsFingerprint() === $expected->termsFingerprint()
            && $this->sameInstant($existing->effectiveFrom, $expected->effectiveFrom)
            && $this->sameInstant($existing->effectiveUntil, $expected->effectiveUntil);
    }

    private function sameInstant(?\DateTimeImmutable $left, ?\DateTimeImmutable $right): bool
    {
        if ($left === null || $right === null) {
            return $left === null && $right === null;
        }

        return $left->format('U.u') === $right->format('U.u');
    }

    private function isSubscriptionRenewalDescendant(string $subscriptionId, string $ancestorId): bool
    {
        $visited = [];
        $currentId = $subscriptionId;
        while (! isset($visited[$currentId])) {
            $visited[$currentId] = true;
            $row = DB::table('commercial_subscriptions')->where('id', $currentId)
                ->first(['id', 'replaces_subscription_id']);
            if ($row === null) {
                return false;
            }
            $parent = $this->rowValue($row, 'replaces_subscription_id');
            if (! is_string($parent) || $parent === '') {
                return false;
            }
            if ($parent === $ancestorId) {
                return true;
            }
            $currentId = $parent;
        }

        return false;
    }

    private function assertProductCompatibility(object $subscription, CommercialAddonType $type): void
    {
        $definition = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $this->stringValue(
                $this->rowValue($subscription, 'product_reference'), 'Subscription product reference',
            ))
            // The base contract binds a published Product version. Its current
            // new-sale state does not change compatibility for that contract.
            ->where('versions.version', $this->integerValue($this->rowValue($subscription, 'product_version')))
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->value('versions.definition');
        if (! is_string($definition)) {
            throw new InvalidArgumentException('Purchased add-on product compatibility is unavailable.');
        }
        try {
            $decoded = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Purchased add-on product compatibility is unavailable.', previous: $exception);
        }
        $allowed = is_array($decoded) ? ($decoded['allowed_addon_types'] ?? null) : null;
        if (! is_array($allowed) || ! in_array($type->value, $allowed, true)) {
            throw new InvalidArgumentException('Purchased add-on is incompatible with the base product.');
        }
    }

    private function definitionFromRow(object $row): CommercialPurchasedAddonDefinition
    {
        $terms = $this->decodeTerms($this->stringValue($this->rowValue($row, 'accepted_terms'), 'Purchased add-on terms'));
        $effectiveUntil = $this->rowValue($row, 'effective_until');
        $independentService = $this->rowValue($row, 'independent_service_reference');

        $definition = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::from($this->stringValue($this->rowValue($row, 'addon_type'), 'Purchased add-on type')),
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Purchased add-on subject'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account'),
            $this->stringValue($this->rowValue($row, 'addon_reference'), 'Purchased add-on reference'),
            $this->integerValue($this->rowValue($row, 'addon_version')),
            $this->stringValue($this->rowValue($row, 'idempotency_key'), 'Purchased add-on idempotency key'),
            $this->nullableIdentifier($this->rowValue($row, 'base_subscription_id')),
            $this->nullableString($independentService),
            $terms,
            new \DateTimeImmutable($this->stringValue($this->rowValue($row, 'effective_from'), 'Purchased add-on start')),
            $effectiveUntil === null ? null : new \DateTimeImmutable($this->stringValue($effectiveUntil, 'Purchased add-on end')),
        );
        $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
            'Purchased add-on terms fingerprint');
        if (! hash_equals($fingerprint, $definition->termsFingerprint())) {
            throw new InvalidArgumentException('Purchased add-on accepted terms integrity check failed.');
        }

        return $definition;
    }

    /** @return array<string,mixed> */
    private function definitionSnapshot(string $id, CommercialPurchasedAddonDefinition $definition,
        CommercialAddonState $state, int $revision, ?string $replacesAddonId = null): array
    {
        $snapshot = [
            'addon_id' => $id,
            'addon_type' => $definition->type->value,
            'subject_reference' => $definition->subjectReference,
            'commercial_account_reference' => $definition->commercialAccountReference,
            'addon_reference' => $definition->addonReference,
            'addon_version' => $definition->addonVersion,
            'idempotency_key' => $definition->idempotencyKey,
            'base_subscription_id' => $definition->baseSubscription?->value,
            'independent_service_reference' => $definition->independentServiceReference,
            'accepted_terms_fingerprint' => $definition->termsFingerprint(),
            'effective_from' => $definition->effectiveFrom->format(DATE_ATOM),
            'effective_until' => $definition->effectiveUntil?->format(DATE_ATOM),
            'state' => $state->value,
            'revision' => $revision,
        ];
        if ($replacesAddonId !== null) {
            $snapshot['replaces_addon_id'] = $replacesAddonId;
        }

        return $snapshot;
    }

    /** @return array<string,mixed> */
    private function rowSnapshot(object $row, CommercialAddonState $state, int $revision): array
    {
        return [
            'addon_id' => $this->stringValue($this->rowValue($row, 'id'), 'Purchased add-on identity'),
            'addon_type' => $this->stringValue($this->rowValue($row, 'addon_type'), 'Purchased add-on type'),
            'subject_reference' => $this->stringValue($this->rowValue($row, 'subject_reference'), 'Purchased add-on subject'),
            'commercial_account_reference' => $this->stringValue($this->rowValue($row, 'commercial_account_reference'),
                'Commercial account'),
            'addon_reference' => $this->stringValue($this->rowValue($row, 'addon_reference'), 'Purchased add-on reference'),
            'addon_version' => $this->integerValue($this->rowValue($row, 'addon_version')),
            'idempotency_key' => $this->stringValue($this->rowValue($row, 'idempotency_key'),
                'Purchased add-on idempotency key'),
            'base_subscription_id' => $this->rowValue($row, 'base_subscription_id'),
            'independent_service_reference' => $this->rowValue($row, 'independent_service_reference'),
            'replaces_addon_id' => $this->rowValue($row, 'replaces_addon_id'),
            'accepted_terms_fingerprint' => $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
                'Purchased add-on terms fingerprint'),
            'state' => $state->value,
            'revision' => $revision,
        ];
    }

    /** @param array<string,mixed> $snapshot */
    private function history(string $addonId, int $revision, ?CommercialAddonState $from,
        CommercialAddonState $to, CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        try {
            $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Purchased add-on history is unavailable.', previous: $exception);
        }
        DB::table('commercial_purchased_addon_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'addon_id' => $addonId,
            'revision' => $revision,
            'from_state' => $from?->value,
            'to_state' => $to->value,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'snapshot' => $encoded,
            'recorded_at' => now(),
        ]);
    }

    private function lockIdentity(CommercialPurchasedAddonDefinition $definition): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            'commercial-purchased-addon:'.$definition->subjectReference.':'.$definition->commercialAccountReference
                .':'.$definition->addonReference,
        ]);
    }

    private function lockIdempotency(CommercialPurchasedAddonDefinition $definition): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            'commercial-purchased-addon-idempotency:'.implode("\0", [
                $definition->subjectReference,
                $definition->commercialAccountReference,
                $definition->idempotencyKey,
            ]),
        ]);
    }

    private function lockEntitlementScope(CommercialPurchasedAddonDefinition $definition): void
    {
        CommercialEntitlementScopeLock::acquire(
            $definition->subjectReference,
            $definition->commercialAccountReference,
        );
    }

    /** @return array<string,mixed> */
    private function decodeTerms(string $value): array
    {
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Purchased add-on terms are unavailable.', previous: $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Purchased add-on terms are unavailable.');
        }
        $result = [];
        foreach ($decoded as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Purchased add-on terms are unavailable.');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || preg_match('//u', $reason) !== 1
            || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Purchased add-on reason is unavailable.');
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

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Purchased add-on service reference is unavailable.');
        }

        return $value;
    }

    private function nullableIdentifier(mixed $value): ?CanonicalIdentifier
    {
        return $value === null ? null : CanonicalIdentifier::fromString($this->stringValue($value,
            'Purchased add-on subscription identity'));
    }

    /** @param array<array-key,mixed> $value
     * @return array<string,mixed>
     */
    private function mapValue(array $value, string $label): array
    {
        $result = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException($label.' is unavailable.');
            }
            $result[$key] = $item;
        }

        return $result;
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
}
