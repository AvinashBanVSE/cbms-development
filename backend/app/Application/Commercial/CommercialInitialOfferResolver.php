<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Execution\CapacityReservation;
use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationCapacity;
use App\Application\Provisioning\CreationPlan;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Resolves exactly one active, published Trial offer for authorized onboarding context. */
final class CommercialInitialOfferResolver
{
    /** Re-resolve an accepted regular offer against the current catalogue boundary. */
    public function assertSelectedRegular(CommercialInitialOffer $offer): void
    {
        $selection = $offer->regularOfferSelection;
        $subscription = $offer->subscription;
        if ($offer->activation !== CommercialSubscriptionState::Active || $selection === null
            || $selection->price->productReference !== $subscription->productReference
            || $selection->price->productVersion !== $subscription->productVersion
            || $selection->price->commercialContextReference !== $offer->commercialContext
            || $subscription->acceptedTerms !== $selection->snapshot()
            || ($offer->provider !== null
                && ($offer->provider->value !== $selection->agreement->definition->providerReference
                    || $offer->providerAgreementReference !== $selection->agreement->agreementReference
                    || $offer->providerAgreementVersion !== $selection->agreement->agreementVersion))) {
            throw new InvalidArgumentException('Selected regular commercial offer is unavailable.');
        }

        $current = (new CommercialOfferResolver)->resolve(
            $selection->agreement->definition->providerReference,
            $selection->price->productReference,
            $selection->price->productVersion,
            $selection->price->commercialContextReference,
            $selection->price->eligibilityReference,
            $selection->termReference,
            CarbonImmutable::now()->toDateTimeImmutable(),
        );
        if ($current->snapshot() !== $selection->snapshot()) {
            throw new InvalidArgumentException('Selected regular commercial offer has changed.');
        }
    }

    public function configuredTrial(
        TrustedContext $actor,
        CreationPlan $plan,
        string $acceptanceReference,
        string $activationEvidence,
    ): CommercialInitialOffer {
        if (DB::transactionLevel() < 1 || $actor->purpose !== 'provisioning'
            || $actor->actor->value !== $actor->account->value || ! $plan->permitsCreator($actor->kind, $actor->context)
            || ! in_array($plan->kind, [BusinessKind::Provider, BusinessKind::Organization], true)
            || $plan->profile === null || $plan->accountBinding === null) {
            throw new InvalidArgumentException('Configured initial Trial context is unavailable.');
        }
        foreach ([$acceptanceReference, $activationEvidence] as $reference) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Initial Trial acceptance evidence is unavailable.');
            }
        }
        SecurityChangeFence::acquire();

        $family = $plan->kind === BusinessKind::Provider
            ? CommercialSubscriptionFamily::ServiceProvider : CommercialSubscriptionFamily::Customer;
        $provider = $actor->kind === 'provider' ? $actor->context : $plan->selectedProvider;
        if ($family === CommercialSubscriptionFamily::ServiceProvider && $provider !== null) {
            throw new InvalidArgumentException('Configured Service Provider Trial context is unavailable.');
        }
        // Match the authoritative application clock used by the immediately
        // following Subscription activation transition in this transaction.
        $now = CarbonImmutable::now()->toDateTimeImmutable();

        $matches = [];
        $rows = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::InitialOffer->value)
            ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->select(['catalogues.stable_reference', 'versions.version', 'versions.definition'])
            ->sharedLock()->get();
        foreach ($rows as $row) {
            $configuration = $this->decode($this->stringValue($this->rowValue($row, 'definition')));
            if ($configuration->family !== $family || $configuration->providerReference !== $provider?->value) {
                continue;
            }
            $effectiveFrom = CarbonImmutable::instance($configuration->effectiveFrom);
            $effectiveUntil = $configuration->effectiveUntil === null
                ? null : CarbonImmutable::instance($configuration->effectiveUntil);
            $point = CarbonImmutable::instance($now);
            if ($point->lt($effectiveFrom) || ($effectiveUntil !== null && ! $point->lt($effectiveUntil))) {
                continue;
            }
            $matches[] = [$row, $configuration];
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Configured initial Trial is missing or ambiguous.');
        }
        [$row, $configuration] = $matches[0];

        $productRow = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $configuration->productReference)
            ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
            ->where('versions.version', $configuration->productVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->select(['versions.id', 'versions.definition'])->sharedLock()->first();
        if ($productRow === null) {
            throw new InvalidArgumentException('Configured initial Trial product is unavailable.');
        }
        $product = $this->product($this->stringValue($this->rowValue($productRow, 'definition')));
        if ($product->family !== $family) {
            throw new InvalidArgumentException('Configured initial Trial product family is unavailable.');
        }

        $capacity = new CreationCapacity($configuration->userCapacityReference,
            $configuration->providerCustomerCapacityReference, null);
        $this->assertCapacityReference(
            $configuration->userCapacityReference,
            $this->stringValue($this->rowValue($productRow, 'id')),
            $product,
        );
        if ($configuration->providerCustomerCapacityReference !== null) {
            if ($provider === null) {
                throw new InvalidArgumentException('Configured Provider customer capacity is unavailable.');
            }
            $capacities = new CommercialCapacityReservation(new CapacityReservation);
            $providerSubscription = $capacities->currentSubscription(
                CommercialSubscriptionFamily::ServiceProvider, $provider->value,
            );
            $capacities->definitionForReservationPool($providerSubscription,
                $configuration->providerCustomerCapacityReference, $provider->value);
        }
        try {
            $until = CarbonImmutable::instance($now)->addSeconds($configuration->trialDurationSeconds);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Configured initial Trial duration is unavailable.', previous: $exception);
        }
        $definition = new CommercialSubscriptionDefinition($family, $plan->business->value,
            $configuration->commercialAccountReference, $configuration->productReference,
            $configuration->productVersion, $configuration->acceptedTerms,
            $now, $until->toDateTimeImmutable());

        $providerAgreementReference = null;
        $providerAgreementVersion = null;
        if ($provider !== null) {
            $agreement = (new CommercialProviderAgreementResolver)->resolve(
                $provider->value, $configuration->productReference, $now,
            );
            $termReference = $configuration->acceptedTerms['terms_reference'] ?? null;
            if (! is_string($termReference) || ! in_array($termReference, $agreement->definition->termReferences, true)) {
                throw new InvalidArgumentException('Configured initial Trial terms are outside the current Provider agreement.');
            }
            $providerAgreementReference = $agreement->agreementReference;
            $providerAgreementVersion = $agreement->agreementVersion;
        }

        // Offer acceptance and policy evidence are required from the trusted
        // onboarding caller; the resolver never fabricates those references.
        $stableReference = $this->stringValue($this->rowValue($row, 'stable_reference'));
        $version = $this->integerValue($this->rowValue($row, 'version'));
        $offer = new CommercialInitialOffer($definition, CommercialSubscriptionState::Trial,
            $provider, $configuration->commercialContextReference, $capacity,
            $configuration->reservationSeconds, $acceptanceReference, $activationEvidence,
            $stableReference, $version, $providerAgreementReference, $providerAgreementVersion);
        if ($version < 1) {
            throw new InvalidArgumentException('Configured initial Trial identity is unavailable.');
        }

        return $offer;
    }

    private function assertCapacityReference(
        string $pool,
        string $productVersionId,
        CommercialProductDefinition $product,
    ): void
    {
        $matches = [];
        foreach ($product->capacityReferences as $reference) {
            $capacityVersion = DB::table('commercial_product_capacity_bindings')
                ->where('product_version_id', $productVersionId)
                ->where('capacity_reference', $reference)->sharedLock()->value('capacity_version');
            if ($capacityVersion === null) {
                throw new InvalidArgumentException('Configured initial Trial Product Capacity binding is unavailable.');
            }
            $row = DB::table('commercial_catalogues as catalogues')
                ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Capacity->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
                ->where('versions.version', $this->integerValue($capacityVersion))
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->value('versions.definition');
            if (! is_string($row)) {
                throw new InvalidArgumentException('Configured initial Trial Capacity binding is unavailable.');
            }
            $capacity = $this->capacity($row);
            if ($capacity->kind === CommercialCapacityKind::Client && $capacity->reservationReference === $pool) {
                $matches[] = $reference;
            }
        }
        if (count($matches) !== 1) {
            throw new InvalidArgumentException('Configured initial Trial capacity is not uniquely included in its product.');
        }
    }

    private function product(string $value): CommercialProductDefinition
    {
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Configured initial Trial product is unavailable.', previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Configured initial Trial product is unavailable.');
        }

        return CommercialProductDefinition::fromArray($this->map($decoded));
    }

    private function capacity(string $value): CommercialCapacityDefinition
    {
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Configured initial Trial capacity is unavailable.', previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Configured initial Trial capacity is unavailable.');
        }

        return CommercialCapacityDefinition::fromArray($this->map($decoded));
    }

    private function decode(string $value): CommercialInitialOfferDefinition
    {
        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Configured initial Trial is unavailable.', previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Configured initial Trial is unavailable.');
        }

        return CommercialInitialOfferDefinition::fromArray($this->map($decoded));
    }

    /** @return array<string,mixed> */
    private function map(mixed $value): array
    {
        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('Configured initial Trial is unavailable.');
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Configured initial Trial is unavailable.');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    private function rowValue(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function stringValue(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Configured initial Trial is unavailable.');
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
}
