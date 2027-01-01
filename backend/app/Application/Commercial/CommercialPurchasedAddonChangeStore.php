<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Schedules an accepted end-of-term Purchased Add-on cancellation through the Order lifecycle. */
final readonly class CommercialPurchasedAddonChangeStore
{
    public function __construct(
        private CommercialOrderStore $orders,
        private CommercialPurchasedAddonStore $addons,
    ) {}

    public function createCancellationDraft(
        CommercialPurchasedAddonCancellationDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $scope = DB::table('commercial_purchased_addons')->where('id', $definition->currentAddon->value)
                ->first(['subject_reference', 'commercial_account_reference']);
            if ($scope === null) {
                throw new InvalidArgumentException('Purchased add-on cancellation source is unavailable.');
            }
            $subject = $this->stringValue($this->rowValue($scope, 'subject_reference'), 'Purchased add-on subject');
            $accountReference = $this->stringValue($this->rowValue($scope, 'commercial_account_reference'),
                'Purchased add-on account');
            CommercialEntitlementScopeLock::acquire($subject, $accountReference);
            $addon = DB::table('commercial_purchased_addons')->where('id', $definition->currentAddon->value)
                ->lockForUpdate()->first();
            if ($addon === null
                || $this->stringValue($this->rowValue($addon, 'subject_reference'), 'Purchased add-on subject')
                    !== $subject
                || $this->stringValue($this->rowValue($addon, 'commercial_account_reference'), 'Purchased add-on account')
                    !== $accountReference) {
                throw new InvalidArgumentException('Purchased add-on cancellation source is unavailable.');
            }
            $account = DB::table('commercial_accounts')->where('stable_reference', $accountReference)->first();
            if ($account === null) {
                throw new InvalidArgumentException('Purchased add-on cancellation account is unavailable.');
            }
            $context = $this->stringValue($this->rowValue($account, 'provider_context_reference'),
                'Purchased add-on cancellation context');

            $existingOrder = DB::table('commercial_orders')->where('context_reference', $context)
                ->where('idempotency_key', $definition->idempotencyKey)->first();
            if ($existingOrder !== null) {
                $terms = $this->cancellationTerms($existingOrder);
                if ($terms['current_addon_id'] !== $definition->currentAddon->value
                    || $terms['source_revision'] !== $definition->sourceRevision) {
                    throw new InvalidArgumentException('Commercial order idempotency key conflicts.');
                }
                $existingEffectiveAt = $this->rowValue($existingOrder, 'effective_at');
                $existingExpiresAt = $this->rowValue($existingOrder, 'expires_at');
                if (! is_string($existingEffectiveAt) || $existingEffectiveAt === '') {
                    throw new InvalidArgumentException('Scheduled Purchased Add-on boundary is unavailable.');
                }

                return $this->orders->createDraft(new CommercialOrderDefinition(
                    $context,
                    $accountReference,
                    $subject,
                    'purchased_addon.cancellation',
                    $terms,
                    CarbonImmutable::parse($existingEffectiveAt)->toDateTimeImmutable(),
                    $existingExpiresAt === null ? null : CarbonImmutable::parse(
                        $this->stringValue($existingExpiresAt, 'Scheduled Purchased Add-on expiry'))->toDateTimeImmutable(),
                    $definition->idempotencyKey,
                ), $actor, $reason);
            }

            $snapshot = $this->addons->snapshot($definition->currentAddon);
            $state = CommercialAddonState::tryFrom($this->stringValue($snapshot['state'] ?? null,
                'Purchased add-on state'));
            $revision = $this->integerValue($snapshot['revision'] ?? null, 'Purchased add-on revision');
            if ($revision !== $definition->sourceRevision
                || ! in_array($state, [CommercialAddonState::Active, CommercialAddonState::Suspended], true)) {
                throw new InvalidArgumentException('Purchased add-on cancellation source is unavailable.');
            }

            $effectiveUntil = $this->rowValue($addon, 'effective_until');
            if (! is_string($effectiveUntil) || $effectiveUntil === '') {
                throw new InvalidArgumentException('Purchased add-on cancellation boundary is unavailable.');
            }
            try {
                $effectiveAt = CarbonImmutable::parse($effectiveUntil);
            } catch (\Throwable $exception) {
                throw new InvalidArgumentException('Purchased add-on cancellation boundary is unavailable.',
                    previous: $exception);
            }
            if (CarbonImmutable::now()->gte($effectiveAt)) {
                throw new InvalidArgumentException('Purchased add-on cancellation request is past its effective time.');
            }

            if (DB::table('commercial_orders')->where('commercial_account_reference', $accountReference)
                ->where('subject_reference', $subject)->where('operation_reference', 'purchased_addon.cancellation')
                ->whereIn('state', [CommercialOrderState::Draft->value, CommercialOrderState::Pending->value])
                ->where('idempotency_key', '<>', $definition->idempotencyKey)
                ->whereRaw("accepted_terms->>'current_addon_id' = ?", [$definition->currentAddon->value])->exists()) {
                throw new InvalidArgumentException('Another scheduled Purchased Add-on change already exists.');
            }

            $terms = [
                'change_type' => 'purchased_addon_cancellation',
                'current_addon_id' => $definition->currentAddon->value,
                'source_revision' => $revision,
                'source_terms' => $this->stringValue($snapshot['accepted_terms_fingerprint'] ?? null,
                    'Purchased add-on accepted terms'),
            ];

            return $this->orders->createDraft(new CommercialOrderDefinition(
                $context,
                $accountReference,
                $subject,
                'purchased_addon.cancellation',
                $terms,
                $effectiveAt->toDateTimeImmutable(),
                null,
                $definition->idempotencyKey,
            ), $actor, $reason);
        }, 3);
    }

    /** A scheduled Add-on cancellation may be withdrawn before its effective time. */
    public function withdrawBeforeEffectiveTime(
        CanonicalIdentifier $order,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($order, $expectedRevision, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $scope = DB::table('commercial_orders')->where('id', $order->value)
                ->first(['subject_reference', 'commercial_account_reference']);
            if ($scope === null) {
                throw new InvalidArgumentException('Scheduled Purchased Add-on change is unavailable for withdrawal.');
            }
            $subject = $this->stringValue($this->rowValue($scope, 'subject_reference'), 'Commercial order subject');
            $accountReference = $this->stringValue($this->rowValue($scope, 'commercial_account_reference'),
                'Commercial order account');
            $row = DB::table('commercial_orders')->where('id', $order->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Scheduled Purchased Add-on change is unavailable for withdrawal.');
            }
            if ($this->stringValue($this->rowValue($row, 'subject_reference'), 'Commercial order subject') !== $subject
                || $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial order account')
                    !== $accountReference) {
                throw new InvalidArgumentException('Scheduled Purchased Add-on change is unavailable for withdrawal.');
            }
            CommercialEntitlementScopeLock::acquire($subject, $accountReference);
            $orderSnapshot = $this->orders->snapshot($order);
            $operation = $this->stringValue($orderSnapshot['operation_reference'] ?? null,
                'Commercial order operation');
            $state = CommercialOrderState::tryFrom($this->stringValue($orderSnapshot['state'] ?? null,
                'Commercial order state'));
            $revision = $this->integerValue($orderSnapshot['revision'] ?? null, 'Commercial order revision');
            if ($operation !== 'purchased_addon.cancellation') {
                throw new InvalidArgumentException('Scheduled Purchased Add-on change is unavailable for withdrawal.');
            }
            $terms = $this->cancellationTerms($row);
            if ($revision !== $expectedRevision
                && ! ($state === CommercialOrderState::Cancelled && $revision === $expectedRevision + 1)) {
                throw new InvalidArgumentException('Scheduled Purchased Add-on change is unavailable for withdrawal.');
            }
            $replay = $state === CommercialOrderState::Cancelled && $revision === $expectedRevision + 1;
            if (! $replay) {
                if (! in_array($state, [CommercialOrderState::Draft, CommercialOrderState::Pending], true)) {
                    throw new InvalidArgumentException('Scheduled Purchased Add-on change is unavailable for withdrawal.');
                }
                $effectiveAt = $this->rowValue($row, 'effective_at');
                if (! is_string($effectiveAt) || $effectiveAt === ''
                    || CarbonImmutable::now()->gte(CarbonImmutable::parse($effectiveAt))) {
                    throw new InvalidArgumentException('Scheduled Purchased Add-on change can only be withdrawn before its effective time.');
                }
                $addon = DB::table('commercial_purchased_addons')->where('id', $terms['current_addon_id'])
                    ->lockForUpdate()->first();
                if ($addon === null
                    || $this->stringValue($this->rowValue($addon, 'subject_reference'), 'Purchased add-on subject')
                        !== $this->stringValue($this->rowValue($row, 'subject_reference'), 'Commercial order subject')
                    || $this->stringValue($this->rowValue($addon, 'commercial_account_reference'), 'Purchased add-on account')
                        !== $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial order account')) {
                    throw new InvalidArgumentException('Scheduled Purchased Add-on source is unavailable for withdrawal.');
                }
                $addonSnapshot = $this->addons->snapshot(CanonicalIdentifier::fromString($terms['current_addon_id']));
                $addonState = CommercialAddonState::tryFrom($this->stringValue($addonSnapshot['state'] ?? null,
                    'Purchased add-on state'));
                $addonEffectiveUntil = $this->rowValue($addon, 'effective_until');
                $orderEffectiveAt = $this->rowValue($row, 'effective_at');
                if (($addonSnapshot['revision'] ?? null) !== $terms['source_revision']
                    || ($addonSnapshot['accepted_terms_fingerprint'] ?? null) !== $terms['source_terms']
                    || ! in_array($addonState, [CommercialAddonState::Active, CommercialAddonState::Suspended], true)
                    || ! is_string($addonEffectiveUntil) || ! is_string($orderEffectiveAt)
                    || ! CarbonImmutable::parse($addonEffectiveUntil)->equalTo(CarbonImmutable::parse($orderEffectiveAt))) {
                    throw new InvalidArgumentException('Scheduled Purchased Add-on source is unavailable for withdrawal.');
                }
            }

            return $this->orders->cancel($order, $expectedRevision, $actor, $reason);
        }, 3);
    }

    /** @return array{change_type:string,current_addon_id:string,source_revision:int,source_terms:string} */
    private function cancellationTerms(object $row): array
    {
        $encoded = $this->stringValue($this->rowValue($row, 'accepted_terms'), 'Commercial order terms');
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Scheduled Purchased Add-on terms are unavailable.', previous: $exception);
        }
        if (! is_array($terms) || array_is_list($terms)
            || ($terms['change_type'] ?? null) !== 'purchased_addon_cancellation'
            || ! is_string($terms['current_addon_id'] ?? null)
            || ! is_int($terms['source_revision'] ?? null) || $terms['source_revision'] < 1
            || ! is_string($terms['source_terms'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $terms['source_terms']) !== 1) {
            throw new InvalidArgumentException('Scheduled Purchased Add-on terms are unavailable.');
        }
        $keys = array_keys($terms);
        sort($keys);
        if ($keys !== ['change_type', 'current_addon_id', 'source_revision', 'source_terms']) {
            throw new InvalidArgumentException('Scheduled Purchased Add-on terms are unavailable.');
        }

        return $terms;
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

    private function integerValue(mixed $value, string $label): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^(0|[1-9][0-9]*)$/D', $value) === 1) {
            return (int) $value;
        }

        throw new InvalidArgumentException($label.' is unavailable.');
    }
}
