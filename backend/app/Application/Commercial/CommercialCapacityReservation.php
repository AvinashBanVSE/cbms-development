<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Execution\CapacityReservation;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Binds the existing AR-04 reservation ledger to an eligible commercial
 * subscription and its exact published product capacity definition. The
 * reservation limit includes only versioned Add-on contributions captured in
 * immutable accepted terms and currently effective for that subscription.
 * This does not create entitlements or infer usage and billing policy.
 */
final readonly class CommercialCapacityReservation
{
    public function __construct(private CapacityReservation $reservations) {}

    public function currentSubscription(
        CommercialSubscriptionFamily $family,
        string $subjectReference,
    ): CanonicalIdentifier {
        if (DB::transactionLevel() < 1 || $subjectReference === '') {
            throw new InvalidArgumentException('Commercial capacity subscription is unavailable.');
        }
        $now = CarbonImmutable::now();
        $matches = [];
        foreach (DB::table('commercial_subscriptions')->where('family', $family->value)
            ->where('subject_reference', $subjectReference)
            ->whereIn('state', [CommercialSubscriptionState::Trial->value, CommercialSubscriptionState::Active->value,
                CommercialSubscriptionState::GracePeriod->value])
            ->lockForUpdate()->get(['id', 'effective_from', 'effective_until']) as $row) {
            $from = $this->dateValue($this->rowValue($row, 'effective_from'), 'Subscription effective start');
            $until = $this->rowValue($row, 'effective_until');
            if (! $now->lt($from) && ($until === null || $now->lt($this->dateValue($until, 'Subscription effective end')))) {
                $matches[] = $this->stringValue($this->rowValue($row, 'id'), 'Commercial subscription identity');
            }
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Current commercial subscription is missing or ambiguous.');
        }

        return CanonicalIdentifier::fromString($matches[0]);
    }

    public function definitionForReservationPool(
        CanonicalIdentifier $subscription,
        string $reservationReference,
        string $subjectReference,
    ): CommercialCapacityDefinition {
        if ($reservationReference === '' || $subjectReference === '') {
            throw new InvalidArgumentException('Commercial capacity binding is unavailable.');
        }
        [$row, $product] = $this->eligibleSubscriptionProduct($subscription, $subjectReference);
        $bindings = new CommercialSubscriptionCapacityBindingStore;
        $matches = [];
        foreach ($product->capacityReferences as $reference) {
            [, $capacity] = $bindings->forSubscription(
                $subscription,
                $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product reference'),
                $this->integerValue($this->rowValue($row, 'product_version')),
                $reference,
            );
            if ($capacity->kind === CommercialCapacityKind::Client
                && $capacity->reservationReference === $reservationReference) {
                $matches[] = $capacity;
            }
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Commercial capacity pool is not uniquely included in the subscription product.');
        }

        return $matches[0];
    }

    public function versionBindingForReservationPool(
        CanonicalIdentifier $subscription,
        string $reservationReference,
        string $subjectReference,
    ): CommercialCapacityVersionBinding {
        if ($reservationReference === '' || $subjectReference === '') {
            throw new InvalidArgumentException('Commercial capacity binding is unavailable.');
        }
        [$row, $product] = $this->eligibleSubscriptionProduct($subscription, $subjectReference);
        $bindings = new CommercialSubscriptionCapacityBindingStore;
        $matches = [];
        foreach ($product->capacityReferences as $reference) {
            [$binding, $capacity] = $bindings->forSubscription(
                $subscription,
                $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product reference'),
                $this->integerValue($this->rowValue($row, 'product_version')),
                $reference,
            );
            if ($capacity->kind === CommercialCapacityKind::Client
                && $capacity->reservationReference === $reservationReference) {
                $matches[] = $binding;
            }
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Commercial capacity pool is not uniquely included in the subscription product.');
        }

        return $matches[0];
    }

    public function definitionForKind(
        CanonicalIdentifier $subscription,
        string $subjectReference,
        CommercialCapacityKind $kind,
    ): CommercialCapacityDefinition {
        [$row, $product] = $this->eligibleSubscriptionProduct($subscription, $subjectReference);
        $bindings = new CommercialSubscriptionCapacityBindingStore;
        $matches = [];
        foreach ($product->capacityReferences as $reference) {
            [, $capacity] = $bindings->forSubscription(
                $subscription,
                $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product reference'),
                $this->integerValue($this->rowValue($row, 'product_version')),
                $reference,
            );
            if ($capacity->kind === $kind) {
                $matches[] = $capacity;
            }
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Commercial capacity kind is missing or ambiguous in the current Product.');
        }

        return $matches[0];
    }

    public function reserve(
        CanonicalIdentifier $subscription,
        string $capacityReference,
        string $subjectReference,
        string $attempt,
        int $seconds,
    ): string {
        return DB::transaction(function () use (
            $subscription,
            $capacityReference,
            $subjectReference,
            $attempt,
            $seconds,
        ): string {
            SecurityChangeFence::acquire();
            $scope = DB::table('commercial_subscriptions')->where('id', $subscription->value)
                ->where('subject_reference', $subjectReference)->first(['subject_reference', 'commercial_account_reference']);
            if ($scope === null) {
                throw new InvalidArgumentException('Commercial capacity subscription is unavailable.');
            }
            $account = $this->stringValue($this->rowValue($scope, 'commercial_account_reference'),
                'Commercial account reference');
            CommercialEntitlementScopeLock::acquire($subjectReference, $account);
            $subscriptionRow = DB::table('commercial_subscriptions')->where('id', $subscription->value)
                ->where('subject_reference', $subjectReference)->lockForUpdate()->first();
            if ($subscriptionRow === null
                || $this->stringValue($this->rowValue($subscriptionRow, 'commercial_account_reference'),
                    'Commercial account reference') !== $account) {
                throw new InvalidArgumentException('Commercial capacity subscription is unavailable.');
            }
            $capacity = $this->eligibleCapacity($subscription, $capacityReference, $subjectReference);
            $effectiveLimit = $this->effectiveCapacityLimit(
                $subscription, $subscriptionRow, $capacityReference, $capacity, $subjectReference,
            );
            $this->lockAttempt($attempt, $subjectReference);

            $id = $this->reservations->reserve(
                $capacity->reservationReference,
                $subjectReference,
                $attempt,
                $seconds,
                $effectiveLimit,
                true,
            );
            // A replay must not return a stale hold while cleanup is delayed.
            if (! DB::table('capacity_allocations')->where('id', $id)
                ->whereRaw('expires_at > clock_timestamp()')->exists()) {
                throw new InvalidArgumentException('Commercial capacity reservation has expired.');
            }

            return $id;
        }, 3);
    }

    public function convert(
        CanonicalIdentifier $subscription,
        string $capacityReference,
        string $subjectReference,
        string $allocation,
        string $attempt,
    ): void {
        DB::transaction(function () use (
            $subscription,
            $capacityReference,
            $subjectReference,
            $allocation,
            $attempt,
        ): void {
            SecurityChangeFence::acquire();
            $scope = DB::table('commercial_subscriptions')->where('id', $subscription->value)
                ->where('subject_reference', $subjectReference)->first(['subject_reference', 'commercial_account_reference']);
            if ($scope === null) {
                throw new InvalidArgumentException('Commercial capacity account binding is unavailable.');
            }
            $account = $this->stringValue($this->rowValue($scope, 'commercial_account_reference'),
                'Commercial capacity account');
            CommercialEntitlementScopeLock::acquire($subjectReference, $account);
            $current = DB::table('commercial_subscriptions')->where('id', $subscription->value)
                ->where('subject_reference', $subjectReference)->lockForUpdate()->first();
            if ($current === null
                || $this->stringValue($this->rowValue($current, 'commercial_account_reference'),
                    'Commercial capacity account') !== $account) {
                throw new InvalidArgumentException('Commercial capacity account binding is unavailable.');
            }
            $capacity = $this->eligibleCapacity($subscription, $capacityReference, $subjectReference);
            $this->lockAttempt($attempt, $subjectReference);
            $this->reservations->convert($capacity->reservationReference, $allocation, $attempt);
            // The shared converter now holds the allocation lock. Roll the outer
            // transaction back if the allocation belongs to a different subject.
            if (! DB::table('capacity_allocations')->where('id', $allocation)
                ->where('subject_key', $subjectReference)->exists()) {
                throw new InvalidArgumentException('Commercial capacity allocation binding is unavailable.');
            }
        }, 3);
    }

    private function lockAttempt(string $attempt, string $subject): void
    {
        $operation = DB::table('execution_attempts')->where('id', $attempt)
            ->where('owner', 'Commercial')->where('operation', 'commercial.capacity.reserve')
            ->where('status', 'pending')->where('context_key', $subject)->lockForUpdate()->first(['id']);
        if ($operation === null) {
            throw new InvalidArgumentException('Commercial capacity attempt binding is unavailable.');
        }
    }

    private function effectiveCapacityLimit(
        CanonicalIdentifier $subscription,
        object $subscriptionRow,
        string $capacityReference,
        CommercialCapacityDefinition $capacity,
        string $subjectReference,
    ): ?int {
        $version = (new CommercialSubscriptionCapacityBindingStore)->forSubscription(
            $subscription,
            $this->stringValue($this->rowValue($subscriptionRow, 'product_reference'), 'Subscription Product reference'),
            $this->integerValue($this->rowValue($subscriptionRow, 'product_version')),
            $capacityReference,
        )[0]->capacityVersion;
        $pool = DB::table('capacity_pools')->where('pool_key', $capacity->reservationReference)->first(['limit_value']);
        if ($pool === null) {
            throw new InvalidArgumentException('Commercial capacity pool is unavailable.');
        }
        $base = $this->rowValue($pool, 'limit_value');
        if ($base !== null && (! is_numeric($base) || (int) $base < 0)) {
            throw new InvalidArgumentException('Commercial capacity limit is unavailable.');
        }
        $baseLimit = $base === null ? null : (int) $base;
        $now = CarbonImmutable::now();
        $contributions = [];
        $rows = DB::table('commercial_purchased_addons')
            ->where('subject_reference', $subjectReference)
            ->where('commercial_account_reference', $this->stringValue(
                $this->rowValue($subscriptionRow, 'commercial_account_reference'), 'Commercial account reference'))
            ->whereIn('base_subscription_id', $this->subscriptionLineage($subscription, $subscriptionRow))
            ->where('addon_type', CommercialAddonType::Capacity->value)
            ->where('state', CommercialAddonState::Active->value)
            ->where('effective_from', '<=', $now)
            ->where(static function (Builder $query) use ($now): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>', $now);
            })->lockForUpdate()->get();
        foreach ($rows as $row) {
            $encoded = $this->stringValue($this->rowValue($row, 'accepted_terms'), 'Purchased Add-on accepted terms');
            $fingerprint = hash('sha256', $encoded);
            if (! hash_equals($this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
                'Purchased Add-on terms fingerprint'), $fingerprint)) {
                throw new InvalidArgumentException('Purchased Add-on accepted terms integrity is unavailable.');
            }
            try {
                $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Purchased Add-on accepted terms are unavailable.', previous: $exception);
            }
            if (! is_array($terms) || ! is_int($terms['quantity'] ?? 1) || ($terms['quantity'] ?? 1) < 1) {
                throw new InvalidArgumentException('Purchased Add-on accepted quantity is unavailable.');
            }
            $definition = $this->publishedAddonDefinition($row);
            $quantity = $terms['quantity'] ?? 1;
            if (! $definition->permitsQuantity($quantity)) {
                throw new InvalidArgumentException('Purchased Add-on quantity is outside its published bounds.');
            }
            if (! $definition->appliesTo(
                CommercialSubscriptionFamily::from($this->stringValue($this->rowValue($subscriptionRow, 'family'), 'Subscription family')),
                $this->stringValue($this->rowValue($subscriptionRow, 'product_reference'), 'Subscription Product reference'),
                $this->integerValue($this->rowValue($subscriptionRow, 'product_version')),
            )) {
                continue;
            }
            $expected = $definition->contributionForCapacity($capacityReference, $version);
            if ($expected === null) {
                // Historical published versions without values are preserved and contribute nothing.
                continue;
            }
            $acceptedList = $terms['capacity_contributions'] ?? null;
            $publishedSnapshot = array_map(
                static fn (CommercialAddonCapacityContribution $contribution): array => $contribution->toArray(),
                $definition->capacityContributions,
            );
            if (! is_array($acceptedList) || ! array_is_list($acceptedList)
                || $acceptedList !== $publishedSnapshot
                || ! in_array($expected->toArray(), $acceptedList, true)
                || $expected->measurementUnit !== $capacity->measurementUnit) {
                throw new InvalidArgumentException('Purchased Add-on capacity terms do not match their published version.');
            }
            $contributions[] = [
                'composition' => $expected->composition,
                'per_unit' => $expected->perUnitContribution,
                'quantity' => $quantity,
            ];
        }

        return CommercialCapacityComposition::effectiveLimit($baseLimit, $contributions);
    }

    /** @return list<string> */
    private function subscriptionLineage(CanonicalIdentifier $subscription, object $current): array
    {
        $subject = $this->stringValue($this->rowValue($current, 'subject_reference'), 'Subscription subject');
        $account = $this->stringValue($this->rowValue($current, 'commercial_account_reference'),
            'Commercial account reference');
        $ids = [];
        $seen = [];
        $cursor = $current;
        do {
            $id = $this->stringValue($this->rowValue($cursor, 'id'), 'Commercial subscription identity');
            if (isset($seen[$id])) {
                throw new InvalidArgumentException('Commercial subscription replacement lineage is unavailable.');
            }
            $seen[$id] = true;
            $ids[] = $id;
            $parentId = $this->rowValue($cursor, 'replaces_subscription_id');
            if ($parentId === null) {
                break;
            }
            if (! is_string($parentId) || $parentId === '' || isset($seen[$parentId])) {
                throw new InvalidArgumentException('Commercial subscription replacement lineage is unavailable.');
            }
            $parent = DB::table('commercial_subscriptions')->where('id', $parentId)->sharedLock()->first();
            if ($parent === null
                || $this->stringValue($this->rowValue($parent, 'subject_reference'), 'Subscription subject') !== $subject
                || $this->stringValue($this->rowValue($parent, 'commercial_account_reference'),
                    'Commercial account reference') !== $account) {
                throw new InvalidArgumentException('Commercial subscription replacement lineage is unavailable.');
            }
            $cursor = $parent;
        } while (true);

        if ($ids[0] !== $subscription->value) {
            throw new InvalidArgumentException('Commercial subscription replacement lineage is unavailable.');
        }

        return $ids;
    }

    private function publishedAddonDefinition(object $row): CommercialAddonDefinition
    {
        $encoded = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::AddonType->value)
            ->where('catalogues.stable_reference', $this->stringValue($this->rowValue($row, 'addon_reference'), 'Add-on reference'))
            ->where('versions.version', $this->integerValue($this->rowValue($row, 'addon_version')))
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->sharedLock()->value('versions.definition');
        if (! is_string($encoded)) {
            throw new InvalidArgumentException('Purchased Add-on published version is unavailable.');
        }
        try {
            $value = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Purchased Add-on published version is unavailable.', previous: $exception);
        }
        if (! is_array($value)) {
            throw new InvalidArgumentException('Purchased Add-on published version is unavailable.');
        }

        return CommercialAddonDefinition::fromArray($value);
    }

    private function eligibleCapacity(
        CanonicalIdentifier $subscription,
        string $capacityReference,
        string $subjectReference,
    ): CommercialCapacityDefinition {
        if ($capacityReference === '' || $subjectReference === '') {
            throw new InvalidArgumentException('Commercial capacity binding is unavailable.');
        }

        [$row, $productDefinition] = $this->eligibleSubscriptionProduct($subscription, $subjectReference);
        if (! in_array($capacityReference, $productDefinition->capacityReferences, true)) {
            throw new InvalidArgumentException('Commercial capacity is not included in the published product.');
        }
        [, $capacity] = (new CommercialSubscriptionCapacityBindingStore)->forSubscription(
            $subscription,
            $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product reference'),
            $this->integerValue($this->rowValue($row, 'product_version')),
            $capacityReference,
        );
        if ($capacity->kind === CommercialCapacityKind::UnifiedStorage) {
            throw new InvalidArgumentException('Unified storage requires usage-based capacity admission.');
        }
        if ($capacity->reservationReference === '') {
            throw new InvalidArgumentException('Commercial capacity definition is unavailable.');
        }

        return $capacity;
    }

    /** @return array{object,CommercialProductDefinition} */
    private function eligibleSubscriptionProduct(CanonicalIdentifier $subscription, string $subjectReference): array
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Commercial capacity requires an active transaction.');
        }
        $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->lockForUpdate()->first();
        if ($row === null
            || $this->stringValue($this->rowValue($row, 'subject_reference'), 'Subscription subject') !== $subjectReference) {
            throw new InvalidArgumentException('Commercial capacity subscription binding is unavailable.');
        }
        $this->assertAcceptedTermsIntegrity($row);
        $state = CommercialSubscriptionState::tryFrom($this->stringValue(
            $this->rowValue($row, 'state'),
            'Subscription state',
        ));
        if (! in_array($state, [
            CommercialSubscriptionState::Trial,
            CommercialSubscriptionState::Active,
            CommercialSubscriptionState::GracePeriod,
        ], true)) {
            throw new InvalidArgumentException('Commercial subscription is not eligible for capacity reservation.');
        }
        $this->assertCurrentTerm($row);
        $product = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $this->stringValue(
                $this->rowValue($row, 'product_reference'),
                'Subscription product reference',
            ))
            // Catalogue sale eligibility does not invalidate an effective contract.
            // Capacity remains bound to the exact accepted Product version.
            ->where('versions.version', $this->integerValue($this->rowValue($row, 'product_version')))
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->sharedLock()->value('versions.definition');
        if (! is_string($product)) {
            throw new InvalidArgumentException('Commercial subscription product is unavailable.');
        }
        try {
            $decoded = json_decode($product, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial subscription product is unavailable.', previous: $exception);
        }
        $definition = is_array($decoded) ? CommercialProductDefinition::fromArray($decoded) : null;
        if ($definition === null || $definition->family->value !== $this->rowValue($row, 'family')) {
            throw new InvalidArgumentException('Commercial subscription product is unavailable.');
        }

        return [$row, $definition];
    }

    private function assertAcceptedTermsIntegrity(object $row): void
    {
        $encoded = $this->stringValue($this->rowValue($row, 'accepted_terms'), 'Subscription accepted terms');
        try {
            $terms = $this->mapValue(json_decode($encoded, true, 512, JSON_THROW_ON_ERROR),
                'Subscription accepted terms');
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Subscription accepted terms are unavailable.', previous: $exception);
        }
        $family = CommercialSubscriptionFamily::tryFrom($this->stringValue(
            $this->rowValue($row, 'family'), 'Subscription family',
        ));
        if ($family === null) {
            throw new InvalidArgumentException('Subscription accepted terms are unavailable.');
        }
        $effectiveUntil = $this->rowValue($row, 'effective_until');
        $definition = new CommercialSubscriptionDefinition(
            $family,
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Subscription subject'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account'),
            $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product reference'),
            $this->integerValue($this->rowValue($row, 'product_version')),
            $terms,
            $this->dateValue($this->rowValue($row, 'effective_from'), 'Subscription effective start')->toDateTimeImmutable(),
            $effectiveUntil === null ? null
                : $this->dateValue($effectiveUntil, 'Subscription effective end')->toDateTimeImmutable(),
        );
        $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
            'Subscription accepted terms fingerprint');
        if (! hash_equals($fingerprint, $definition->termsFingerprint())) {
            throw new InvalidArgumentException('Commercial subscription accepted terms integrity check failed.');
        }
    }

    private function assertCurrentTerm(object $row): void
    {
        $now = CarbonImmutable::now();
        $from = $this->dateValue($this->rowValue($row, 'effective_from'), 'Subscription effective start');
        $until = $this->rowValue($row, 'effective_until');
        if ($now->lt($from) || ($until !== null && $now->gte($this->dateValue($until, 'Subscription effective end')))) {
            throw new InvalidArgumentException('Commercial subscription term is not currently valid.');
        }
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
