<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists the exact published Capacity versions accepted by each Subscription. */
final readonly class CommercialSubscriptionCapacityBindingStore
{
    /** @param list<CommercialCapacityVersionBinding> $expectedBindings */
    public function validateForSubscription(
        CommercialSubscriptionDefinition $definition,
        array $expectedBindings,
    ): void {
        $this->requireTransaction();
        $productDefinition = $this->publishedProductDefinition($definition);
        $expected = $this->expectedBindings($expectedBindings, $definition, $productDefinition);
        foreach ($expected ?? [] as $binding) {
            $this->loadDefinition($binding);
        }
    }

    /** @param list<CommercialCapacityVersionBinding> $expectedBindings */
    public function matchesForSubscription(
        CanonicalIdentifier $subscription,
        CommercialSubscriptionDefinition $definition,
        array $expectedBindings,
    ): bool {
        $this->requireTransaction();
        $productDefinition = $this->publishedProductDefinition($definition);
        $expected = $this->expectedBindings($expectedBindings, $definition, $productDefinition) ?? [];
        $persistedCount = DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $subscription->value)->count();
        if ($persistedCount !== count($expected)) {
            return false;
        }
        foreach ($expected as $capacityReference => $binding) {
            [$persisted] = $this->forSubscription(
                $subscription, $definition->productReference, $definition->productVersion, $capacityReference,
            );
            if ($persisted->toArray() !== $binding->toArray()) {
                return false;
            }
        }

        return true;
    }

    /** Verify that every Capacity of the accepted Product has its exact persisted version binding. */
    public function assertPersistedForSubscription(
        CanonicalIdentifier $subscription,
        CommercialSubscriptionDefinition $definition,
    ): void {
        $this->requireTransaction();
        $product = $this->publishedProductDefinition($definition);
        $count = DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $subscription->value)->count();
        if ($count !== count($product->capacityReferences)) {
            throw new InvalidArgumentException('Commercial subscription Capacity bindings are unavailable.');
        }
        foreach ($product->capacityReferences as $reference) {
            $this->forSubscription(
                $subscription,
                $definition->productReference,
                $definition->productVersion,
                $reference,
            );
        }
    }

    /** @param list<CommercialCapacityVersionBinding>|null $expectedBindings */
    public function persistForSubscription(
        CanonicalIdentifier $subscription,
        CommercialSubscriptionDefinition $definition,
        ?array $expectedBindings = null,
    ): void {
        $this->requireTransaction();
        $productDefinition = $this->publishedProductDefinition($definition);
        $expected = $this->expectedBindings($expectedBindings, $definition, $productDefinition);

        foreach ($productDefinition->capacityReferences as $capacityReference) {
            $binding = $expected === null
                ? $this->latestBinding($definition, $capacityReference)
                : ($expected[$capacityReference] ?? throw new InvalidArgumentException(
                    'Commercial subscription Capacity binding is unavailable.',
                ));
            $this->loadDefinition($binding);
            DB::table('commercial_subscription_capacity_bindings')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'subscription_id' => $subscription->value,
                ...$binding->toArray(),
                'created_at' => now(),
            ]);
        }
    }

    /** @return array{CommercialCapacityVersionBinding,CommercialCapacityDefinition} */
    public function forSubscription(
        CanonicalIdentifier $subscription,
        string $productReference,
        int $productVersion,
        string $capacityReference,
    ): array {
        $this->requireTransaction();
        $row = DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $subscription->value)
            ->where('capacity_reference', $capacityReference)
            ->sharedLock()->first();
        if ($row === null
            || $this->stringValue($row->product_reference ?? null, 'Commercial Capacity product reference') !== $productReference
            || $this->integerValue($row->product_version ?? null, 'Commercial Capacity product version') !== $productVersion) {
            throw new InvalidArgumentException('Commercial subscription Capacity binding is unavailable.');
        }

        $binding = new CommercialCapacityVersionBinding(
            $productReference,
            $productVersion,
            $capacityReference,
            $this->integerValue($row->capacity_version ?? null, 'Commercial Capacity version'),
            CommercialCapacityKind::tryFrom($this->stringValue($row->kind ?? null, 'Commercial Capacity kind'))
                ?? throw new InvalidArgumentException('Commercial subscription Capacity binding is unavailable.'),
            $this->stringValue($row->reservation_reference ?? null, 'Commercial Capacity reservation reference'),
            $this->stringValue($row->definition_fingerprint ?? null, 'Commercial Capacity fingerprint'),
        );

        return [$binding, $this->loadDefinition($binding)];
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Commercial Capacity binding requires an active transaction.');
        }
    }

    private function publishedProductDefinition(CommercialSubscriptionDefinition $subscription): CommercialProductDefinition
    {
        $catalogue = DB::table('commercial_catalogues')
            ->where('record_type', CommercialCatalogueRecordType::Product->value)
            ->where('stable_reference', $subscription->productReference)
            ->sharedLock()->first(['id']);
        if ($catalogue === null) {
            throw new InvalidArgumentException('Commercial subscription Product binding is unavailable.');
        }
        $raw = DB::table('commercial_catalogue_versions')
            ->where('catalogue_id', $catalogue->id)
            ->where('version', $subscription->productVersion)
            ->where('state', CommercialCatalogueVersionState::Published->value)
            ->sharedLock()->value('definition');
        if (! is_string($raw)) {
            throw new InvalidArgumentException('Commercial subscription Product binding is unavailable.');
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial subscription Product binding is unavailable.', previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Commercial subscription Product binding is unavailable.');
        }
        $product = CommercialProductDefinition::fromArray($decoded);
        if ($product->family !== $subscription->family) {
            throw new InvalidArgumentException('Commercial subscription Product binding is unavailable.');
        }

        return $product;
    }

    /** @param array<array-key,mixed>|null $bindings
     * @return array<string,CommercialCapacityVersionBinding>|null
     */
    private function expectedBindings(
        ?array $bindings,
        CommercialSubscriptionDefinition $subscription,
        CommercialProductDefinition $product,
    ): ?array {
        if ($bindings === null) {
            return null;
        }
        if (! array_is_list($bindings)) {
            throw new InvalidArgumentException('Commercial subscription Capacity binding is unavailable.');
        }
        $expected = [];
        foreach ($bindings as $binding) {
            if (! $binding instanceof CommercialCapacityVersionBinding
                || $binding->productReference !== $subscription->productReference
                || $binding->productVersion !== $subscription->productVersion
                || ! in_array($binding->capacityReference, $product->capacityReferences, true)
                || $binding->capacityVersion !== $this->productCapacityVersion($subscription, $binding->capacityReference)
                || isset($expected[$binding->capacityReference])) {
                throw new InvalidArgumentException('Commercial subscription Capacity binding is unavailable.');
            }
            $expected[$binding->capacityReference] = $binding;
        }
        if (array_diff($product->capacityReferences, array_keys($expected)) !== []) {
            throw new InvalidArgumentException('Commercial subscription Capacity binding is unavailable.');
        }

        return $expected;
    }

    private function latestBinding(
        CommercialSubscriptionDefinition $subscription,
        string $capacityReference,
    ): CommercialCapacityVersionBinding {
        $capacityVersion = $this->productCapacityVersion($subscription, $capacityReference);
        $catalogue = DB::table('commercial_catalogues')
            ->where('record_type', CommercialCatalogueRecordType::Capacity->value)
            ->where('stable_reference', $capacityReference)
            ->sharedLock()->first(['id']);
        if ($catalogue === null) {
            throw new InvalidArgumentException('Commercial subscription Capacity binding is unavailable.');
        }
        $version = DB::table('commercial_catalogue_versions')
            ->where('catalogue_id', $catalogue->id)
            ->where('version', $capacityVersion)
            ->where('state', CommercialCatalogueVersionState::Published->value)
            ->sharedLock()->first(['version', 'definition']);
        if ($version === null || ! is_string($version->definition)) {
            throw new InvalidArgumentException('Commercial subscription Capacity binding is unavailable.');
        }
        $definition = $this->decodeDefinition($version->definition);

        return new CommercialCapacityVersionBinding(
            $subscription->productReference,
            $subscription->productVersion,
            $capacityReference,
            $this->integerValue($version->version, 'Commercial Capacity version'),
            $definition->kind,
            $definition->reservationReference,
            hash('sha256', $version->definition),
        );
    }

    private function productCapacityVersion(
        CommercialSubscriptionDefinition $subscription,
        string $capacityReference,
    ): int {
        $version = DB::table('commercial_catalogues as products')
            ->join('commercial_catalogue_versions as product_versions', 'product_versions.catalogue_id', '=', 'products.id')
            ->join('commercial_product_capacity_bindings as bindings',
                'bindings.product_version_id', '=', 'product_versions.id')
            ->where('products.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('products.stable_reference', $subscription->productReference)
            ->where('product_versions.version', $subscription->productVersion)
            ->where('product_versions.state', CommercialCatalogueVersionState::Published->value)
            ->where('bindings.capacity_reference', $capacityReference)
            ->sharedLock()->value('bindings.capacity_version');
        if ($version === null) {
            throw new InvalidArgumentException('Commercial Product Capacity version binding is unavailable.');
        }

        return $this->integerValue($version, 'Commercial Product Capacity version');
    }

    private function loadDefinition(CommercialCapacityVersionBinding $binding): CommercialCapacityDefinition
    {
        $version = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Capacity->value)
            ->where('catalogues.stable_reference', $binding->capacityReference)
            ->where('versions.version', $binding->capacityVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->sharedLock()->first(['versions.definition']);
        if ($version === null || ! is_string($version->definition)
            || ! hash_equals($binding->definitionFingerprint, hash('sha256', $version->definition))) {
            throw new InvalidArgumentException('Commercial subscription Capacity definition integrity check failed.');
        }
        $definition = $this->decodeDefinition($version->definition);
        if ($definition->kind !== $binding->kind || $definition->reservationReference !== $binding->reservationReference) {
            throw new InvalidArgumentException('Commercial subscription Capacity definition integrity check failed.');
        }

        return $definition;
    }

    private function decodeDefinition(string $raw): CommercialCapacityDefinition
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial Capacity definition is unavailable.', previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Commercial Capacity definition is unavailable.');
        }
        $definition = [];
        foreach ($decoded as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial Capacity definition is unavailable.');
            }
            $definition[$key] = $value;
        }

        return CommercialCapacityDefinition::fromArray($definition);
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value, string $label): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        throw new InvalidArgumentException($label.' is unavailable.');
    }
}
