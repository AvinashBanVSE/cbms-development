<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Binds an approved subscription change to the existing Order lifecycle.
 * Execution, payment and entitlement effects remain separately governed.
 */
final readonly class CommercialSubscriptionChangeStore
{
    public function __construct(private CommercialOrderStore $orders) {}

    public function createDraft(
        CommercialSubscriptionChangeDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        if ($definition->type === CommercialSubscriptionChangeType::Amendment) {
            throw new InvalidArgumentException('Commercial subscription amendment execution contract is unavailable.');
        }

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $subscription = DB::table('commercial_subscriptions')
                ->where('id', $definition->currentSubscription->value)->lockForUpdate()->first();
            if ($subscription === null) {
                throw new InvalidArgumentException('Commercial subscription change source is unavailable.');
            }
            $this->assertAcceptedTermsIntegrity($subscription);
            $state = $this->stringValue($this->rowValue($subscription, 'state'), 'Commercial subscription state');
            if (CommercialSubscriptionState::from($state)->isTerminal()) {
                throw new InvalidArgumentException('Terminal commercial subscription cannot be changed.');
            }
            $accountReference = $this->stringValue($this->rowValue($subscription,
                'commercial_account_reference'), 'Commercial subscription account');
            $subjectReference = $this->stringValue($this->rowValue($subscription, 'subject_reference'),
                'Commercial subscription subject');
            $account = DB::table('commercial_accounts')->where('stable_reference', $accountReference)->first();
            if ($account === null) {
                throw new InvalidArgumentException('Commercial subscription change account is unavailable.');
            }
            $contextReference = $this->stringValue($this->rowValue($account, 'provider_context_reference'),
                'Commercial subscription change context');
            $conflict = DB::table('commercial_orders')
                ->where('context_reference', $contextReference)
                ->where('commercial_account_reference', $accountReference)
                ->where('subject_reference', $subjectReference)
                ->where('operation_reference', 'like', 'subscription.%')
                ->whereIn('state', [CommercialOrderState::Draft->value, CommercialOrderState::Pending->value])
                ->where('idempotency_key', '<>', $definition->idempotencyKey)
                ->whereRaw("accepted_terms->>'current_subscription_id' = ?", [$definition->currentSubscription->value])
                ->exists();
            if ($conflict) {
                throw new InvalidArgumentException('Another scheduled commercial change already exists.');
            }
            if (in_array($definition->type, [CommercialSubscriptionChangeType::Upgrade,
                CommercialSubscriptionChangeType::Downgrade], true)) {
                $replacement = $definition->replacementSubscription;
                if ($replacement === null
                    || $replacement->family->value !== $this->stringValue(
                        $this->rowValue($subscription, 'family'), 'Commercial subscription family',
                    )
                    || $replacement->subjectReference !== $subjectReference
                    || $replacement->commercialAccountReference !== $accountReference
                    || ($definition->acceptedTerms['product_reference'] ?? null) !== $replacement->productReference
                    || ($definition->acceptedTerms['product_version'] ?? null) !== $replacement->productVersion) {
                    throw new InvalidArgumentException('Commercial subscription replacement terms are unavailable.');
                }
                $replay = DB::table('commercial_orders')->where('context_reference', $contextReference)
                    ->where('idempotency_key', $definition->idempotencyKey)->exists();
                $this->assertTargetProduct($definition->acceptedTerms,
                    CommercialSubscriptionFamily::from($this->stringValue(
                        $this->rowValue($subscription, 'family'), 'Commercial subscription family',
                    )), ! $replay);
                (new CommercialSubscriptionCapacityBindingStore)->validateForSubscription(
                    $replacement, $definition->capacityBindings ?? [],
                );
            }
            if ($definition->type === CommercialSubscriptionChangeType::Downgrade) {
                $effectiveUntil = $this->rowValue($subscription, 'effective_until');
                if (! is_string($effectiveUntil) || $effectiveUntil === '') {
                    throw new InvalidArgumentException('Commercial downgrade billing boundary is unavailable.');
                }
                try {
                    $nextBillingCycle = new \DateTimeImmutable($effectiveUntil);
                } catch (\Throwable $exception) {
                    throw new InvalidArgumentException('Commercial downgrade billing boundary is unavailable.',
                        previous: $exception);
                }
                if ($definition->effectiveAt === null || $definition->effectiveAt < $nextBillingCycle) {
                    throw new InvalidArgumentException('Commercial downgrade cannot precede the next billing cycle.');
                }
            }
            $effectiveUntil = $this->rowValue($subscription, 'effective_until');
            if ($definition->type === CommercialSubscriptionChangeType::Cancellation
                && $definition->effectiveAt !== null
                && is_string($effectiveUntil)
                && $definition->effectiveAt < new \DateTimeImmutable($effectiveUntil)) {
                throw new InvalidArgumentException('Commercial cancellation cannot precede the current term end.');
            }

            $terms = [
                'change_type' => $definition->type->value,
                'source_revision' => $subscription->revision,
                'source_terms' => $subscription->accepted_terms_fingerprint,
                'current_subscription_id' => $definition->currentSubscription->value,
                'accepted_terms' => $definition->acceptedTerms,
                'replacement_subscription' => $definition->replacementSubscription === null
                    ? null : $this->subscriptionSnapshot($definition->replacementSubscription,
                        $definition->type !== CommercialSubscriptionChangeType::Upgrade),
                'capacity_bindings' => array_map(
                    static fn (CommercialCapacityVersionBinding $binding): array => $binding->toArray(),
                    $definition->capacityBindings ?? [],
                ),
            ];
            $order = new CommercialOrderDefinition(
                $contextReference,
                $accountReference,
                $subjectReference,
                'subscription.'.$definition->type->value,
                $terms,
                $definition->effectiveAt,
                $definition->expiresAt,
                $definition->idempotencyKey,
            );

            return $this->orders->createDraft($order, $actor, $reason);
        }, 3);
    }

    /** @return array<string,mixed> */
    private function subscriptionSnapshot(
        CommercialSubscriptionDefinition $subscription,
        bool $hasAcceptedEffectiveFrom,
    ): array {
        return [
            'family' => $subscription->family->value,
            'subject_reference' => $subscription->subjectReference,
            'commercial_account_reference' => $subscription->commercialAccountReference,
            'product_reference' => $subscription->productReference,
            'product_version' => $subscription->productVersion,
            'accepted_terms' => $subscription->acceptedTerms,
            'effective_from' => $hasAcceptedEffectiveFrom ? CommercialInstant::encode($subscription->effectiveFrom) : null,
            'effective_until' => $subscription->effectiveUntil === null
                ? null : CommercialInstant::encode($subscription->effectiveUntil),
        ];
    }

    /** Withdraw one scheduled subscription change only before its effective time. */
    public function withdrawBeforeEffectiveTime(
        CanonicalIdentifier $order,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($order, $expectedRevision, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_orders')->where('id', $order->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Scheduled commercial change is unavailable for withdrawal.');
            }
            $this->assertAcceptedTermsIntegrity($row);
            $operation = $this->stringValue($this->rowValue($row, 'operation_reference'), 'Commercial order operation');
            $state = CommercialOrderState::from($this->stringValue($this->rowValue($row, 'state'), 'Commercial order state'));
            $currentRevision = $this->integerValue($this->rowValue($row, 'revision'));
            if ($currentRevision !== $expectedRevision
                && ! ($state === CommercialOrderState::Cancelled && $currentRevision === $expectedRevision + 1)) {
                throw new InvalidArgumentException('Scheduled commercial change is unavailable for withdrawal.');
            }
            $terms = $this->decodeTerms($this->stringValue($this->rowValue($row, 'accepted_terms'),
                'Commercial change terms'));
            $changeType = is_string($terms['change_type'] ?? null)
                ? CommercialSubscriptionChangeType::tryFrom($terms['change_type']) : null;
            if ($changeType === null || $operation !== 'subscription.'.$changeType->value
                || ! is_string($terms['current_subscription_id'] ?? null)
                || ! is_int($terms['source_revision'] ?? null)
                || ! is_string($terms['source_terms'] ?? null)
                || ! is_array($terms['accepted_terms'] ?? null) || $terms['accepted_terms'] === []) {
                throw new InvalidArgumentException('Scheduled commercial change terms are unavailable for withdrawal.');
            }
            $replay = $state === CommercialOrderState::Cancelled && $currentRevision === $expectedRevision + 1;
            if (! $replay) {
                if (! in_array($state, [CommercialOrderState::Draft, CommercialOrderState::Pending], true)) {
                    throw new InvalidArgumentException('Scheduled commercial change is unavailable for withdrawal.');
                }
                $effectiveAt = $this->rowValue($row, 'effective_at');
                if (! is_string($effectiveAt) || $effectiveAt === ''
                    || CarbonImmutable::now()->gte(CarbonImmutable::parse($effectiveAt))) {
                    throw new InvalidArgumentException('Scheduled commercial change can only be withdrawn before its effective time.');
                }
            }

            return $this->orders->cancel($order, $expectedRevision, $actor, $reason);
        }, 3);
    }

    /** @param array<string,mixed> $acceptedTerms */
    private function assertTargetProduct(
        array $acceptedTerms,
        CommercialSubscriptionFamily $family,
        bool $requireActiveSale,
    ): void {
        $reference = $acceptedTerms['product_reference'] ?? null;
        $version = $acceptedTerms['product_version'] ?? null;
        if (! is_string($reference) || $reference === '' || ! is_int($version) || $version < 1) {
            throw new InvalidArgumentException('Commercial subscription change Product is unavailable.');
        }

        $query = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $reference)
            ->where('versions.version', $version)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value);
        if ($requireActiveSale) {
            $query->where('catalogues.state', CommercialCatalogueRecordState::Active->value);
        }
        $encoded = $query->sharedLock()->value('versions.definition');
        if (! is_string($encoded)) {
            throw new InvalidArgumentException('Commercial subscription change Product is unavailable.');
        }

        try {
            $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                throw new InvalidArgumentException('Commercial subscription change Product is unavailable.');
            }
            $product = CommercialProductDefinition::fromArray($decoded);
        } catch (JsonException|InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Commercial subscription change Product is unavailable.', previous: $exception);
        }
        if ($product->family !== $family) {
            throw new InvalidArgumentException('Commercial subscription change Product is unavailable.');
        }
    }

    private function rowValue(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function assertAcceptedTermsIntegrity(object $row): void
    {
        $encoded = $this->stringValue($this->rowValue($row, 'accepted_terms'), 'Commercial subscription terms');
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial subscription terms are unavailable.', previous: $exception);
        }
        if (! is_array($terms) || array_is_list($terms)) {
            throw new InvalidArgumentException('Commercial subscription terms are unavailable.');
        }

        $effectiveUntilValue = $this->rowValue($row, 'effective_until');
        if (! is_string($this->rowValue($row, 'family'))
            || CommercialSubscriptionFamily::tryFrom($this->rowValue($row, 'family')) === null
            || ! is_string($this->rowValue($row, 'effective_from'))
            || ($effectiveUntilValue !== null && ! is_string($effectiveUntilValue))) {
            throw new InvalidArgumentException('Commercial subscription terms are unavailable.');
        }
        try {
            $definition = new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::from($this->stringValue($this->rowValue($row, 'family'), 'Subscription family')),
                $this->stringValue($this->rowValue($row, 'subject_reference'), 'Subscription subject'),
                $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Subscription account'),
                $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product'),
                $this->integerValue($this->rowValue($row, 'product_version')),
                $terms,
                new \DateTimeImmutable($this->stringValue($this->rowValue($row, 'effective_from'), 'Subscription start')),
                $effectiveUntilValue === null ? null : new \DateTimeImmutable($effectiveUntilValue),
            );
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Commercial subscription terms are unavailable.', previous: $exception);
        }
        $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
            'Commercial subscription terms fingerprint');
        if (! hash_equals($fingerprint, $definition->termsFingerprint())) {
            throw new InvalidArgumentException('Commercial subscription accepted terms integrity check failed.');
        }
    }

    /** @return array<string,mixed> */
    private function decodeTerms(string $encoded): array
    {
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial change terms are unavailable.', previous: $exception);
        }
        if (! is_array($terms) || array_is_list($terms)) {
            throw new InvalidArgumentException('Commercial change terms are unavailable.');
        }
        $result = [];
        foreach ($terms as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial change terms are unavailable.');
            }
            $result[$key] = $value;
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

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }
}
