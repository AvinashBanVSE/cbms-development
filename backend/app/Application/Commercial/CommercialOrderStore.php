<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists the independent Commercial Order / Scheduled Change lifecycle. */
final readonly class CommercialOrderStore
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CommercialOrderFailureEvidenceVerifier $failureVerifier = new FailClosedCommercialOrderFailureEvidenceVerifier,
        private CommercialSubscriptionActivationEvidenceVerifier $activationVerifier = new FailClosedCommercialSubscriptionActivationEvidenceVerifier,
    ) {}

    public function createDraft(CommercialOrderDefinition $definition, CanonicalIdentifier $actor,
        string $reason): CanonicalIdentifier
    {
        return $this->persistDraft($definition, $actor, $reason, null);
    }

    /** 11.03/10/11. Re-resolve a quoted offer under the catalogue write fence. */
    public function createOfferDraft(CommercialOfferSelection $quote, string $account, string $subject,
        string $operation, string $key, CanonicalIdentifier $actor, string $reason): CanonicalIdentifier
    {
        $definition = new CommercialOrderDefinition($quote->price->commercialContextReference,
            $account, $subject, $operation, $quote->snapshot(), null, null, $key);

        return $this->persistDraft($definition, $actor, $reason, $quote);
    }

    private function persistDraft(CommercialOrderDefinition $definition, CanonicalIdentifier $actor,
        string $reason, ?CommercialOfferSelection $quote): CanonicalIdentifier
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason, $quote): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $account = DB::table('commercial_accounts')->where('stable_reference', $definition->commercialAccountReference)
                ->first();
            if ($account === null || $this->stringValue($this->rowValue($account, 'provider_context_reference'),
                'Commercial order account context') !== $definition->contextReference) {
                throw new InvalidArgumentException('Commercial order account is unavailable.');
            }
            $this->lock('commercial-order:'.$definition->contextReference.':'.$definition->idempotencyKey);
            $existing = DB::table('commercial_orders')->where('context_reference', $definition->contextReference)
                ->where('idempotency_key', $definition->idempotencyKey)->first();
            if ($existing !== null) {
                $this->assertAcceptedTermsIntegrity($existing);
                if ($this->stringValue($this->rowValue($existing, 'commercial_account_reference'), 'Commercial order account')
                        !== $definition->commercialAccountReference
                    || $this->stringValue($this->rowValue($existing, 'subject_reference'), 'Commercial order subject')
                        !== $definition->subjectReference
                    || $this->stringValue($this->rowValue($existing, 'operation_reference'), 'Commercial order operation')
                        !== $definition->operationReference
                    || $this->schedule($existing, 'effective_at') != $definition->effectiveAt
                    || $this->schedule($existing, 'expires_at') != $definition->expiresAt
                    || $this->stringValue($this->rowValue($existing, 'accepted_terms_fingerprint'), 'Commercial order terms')
                        !== $definition->termsFingerprint) {
                    throw new InvalidArgumentException('Commercial order idempotency key conflicts.');
                }

                $order = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial order identity'));
                $this->authority->verify('commercial_orders.create', $actor, [], $this->snapshotFromRow($existing), $reason);

                return $order;
            }
            if ($quote !== null) {
                $price = $quote->price;
                $current = (new CommercialOfferResolver)->resolve(
                    $quote->agreement->definition->providerReference, $price->productReference,
                    $price->productVersion, $definition->contextReference, $price->eligibilityReference,
                    $quote->termReference, CarbonImmutable::now(),
                );
                if ($current->snapshot() !== $definition->acceptedTerms) {
                    throw new InvalidArgumentException('Commercial offer has changed.');
                }
            }
            $id = CanonicalIdentifier::generate();
            $snapshot = $this->snapshotFromDefinition($id->value, $definition, CommercialOrderState::Draft, 1);
            $this->authority->verify('commercial_orders.create', $actor, [], $snapshot, $reason);
            DB::table('commercial_orders')->insert([
                'id' => $id->value, 'context_reference' => $definition->contextReference,
                'commercial_account_reference' => $definition->commercialAccountReference,
                'subject_reference' => $definition->subjectReference, 'operation_reference' => $definition->operationReference,
                'accepted_terms' => $this->encode($definition->acceptedTerms),
                'accepted_terms_fingerprint' => $definition->termsFingerprint,
                'effective_at' => $definition->effectiveAt?->format('Y-m-d\TH:i:s.uP'), 'expires_at' => $definition->expiresAt?->format('Y-m-d\TH:i:s.uP'),
                'idempotency_key' => $definition->idempotencyKey, 'state' => CommercialOrderState::Draft->value,
                'revision' => 1, 'actor_reference' => $actor->value, 'reason' => $reason,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->history($id->value, 1, CommercialOrderState::Draft, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function submit(CanonicalIdentifier $order, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return $this->transition($order, $expectedRevision, CommercialOrderState::Pending, $actor, $reason);
    }

    public function cancel(CanonicalIdentifier $order, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return DB::transaction(function () use ($order, $expectedRevision, $actor, $reason): int {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_orders')->where('id', $order->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Commercial order is unavailable for transition.');
            }
            $this->assertAcceptedTermsIntegrity($row);
            $revision = $this->integerValue($this->rowValue($row, 'revision'));
            $state = CommercialOrderState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial order state'));
            $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial order identity');
            if ($state === CommercialOrderState::Cancelled && $revision === $expectedRevision + 1
                && DB::table('commercial_order_history')->where('order_id', $id)->where('revision', $revision)
                    ->where('state', CommercialOrderState::Cancelled->value)->exists()) {
                $snapshot = ['order_id' => $id, 'state' => CommercialOrderState::Cancelled->value,
                    'revision' => $revision, 'replay' => true];
                $this->authority->verify('commercial_orders.transition', $actor,
                    ['order_id' => $id, 'state' => CommercialOrderState::Cancelled->value, 'revision' => $revision],
                    $snapshot, $reason);

                return $revision;
            }
            if ($revision !== $expectedRevision
                || ! in_array($state, [CommercialOrderState::Draft, CommercialOrderState::Pending], true)) {
                throw new InvalidArgumentException('Commercial order transition is unavailable.');
            }

            return $this->applyTransition($row, $expectedRevision, CommercialOrderState::Cancelled, $actor, $reason);
        }, 3);
    }

    public function expire(CanonicalIdentifier $order, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return DB::transaction(function () use ($order, $expectedRevision, $actor, $reason): int {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_orders')->where('id', $order->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Commercial order is unavailable for transition.');
            }
            $this->assertAcceptedTermsIntegrity($row);
            $revision = $this->integerValue($this->rowValue($row, 'revision'));
            $state = CommercialOrderState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial order state'));
            $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial order identity');
            $expiresAt = $this->rowValue($row, 'expires_at');
            if ($state === CommercialOrderState::Expired && $revision === $expectedRevision + 1
                && is_string($expiresAt)
                && DB::table('commercial_order_history')->where('order_id', $id)->where('revision', $revision)
                    ->where('state', CommercialOrderState::Expired->value)->exists()) {
                $snapshot = ['order_id' => $id, 'state' => CommercialOrderState::Expired->value,
                    'revision' => $revision, 'replay' => true];
                $this->authority->verify('commercial_orders.transition', $actor,
                    ['order_id' => $id, 'state' => CommercialOrderState::Expired->value, 'revision' => $revision],
                    $snapshot, $reason);

                return $revision;
            }
            if ($revision !== $expectedRevision || $state !== CommercialOrderState::Pending
                || ! is_string($expiresAt) || CarbonImmutable::now()->lt(CarbonImmutable::parse($expiresAt))) {
                throw new InvalidArgumentException('Commercial order is not eligible for expiry.');
            }

            return $this->applyTransition($row, $expectedRevision, CommercialOrderState::Expired, $actor, $reason);
        }, 3);
    }

    public function fail(CanonicalIdentifier $order, int $expectedRevision,
        CommercialOrderFailureEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);
        $observed = DB::table('commercial_orders')->where('id', $order->value)->first();
        if ($observed === null || $this->integerValue($this->rowValue($observed, 'revision')) !== $expectedRevision) {
            throw new InvalidArgumentException('Commercial order is unavailable for transition.');
        }
        $binding = $this->failureBinding($observed);
        if ($binding->state !== CommercialOrderState::Pending->value) {
            throw new InvalidArgumentException('Commercial order is not eligible to fail.');
        }
        $this->failureVerifier->verify($binding, $evidence);

        return DB::transaction(function () use ($order, $expectedRevision, $evidence, $actor, $reason, $binding): int {
            SecurityChangeFence::acquire();
            $row = $this->lockOrder($order, $expectedRevision);
            if ($this->failureBinding($row)->toArray() !== $binding->toArray()) {
                throw new InvalidArgumentException('Commercial order failure evidence is unavailable.');
            }
            if ($this->stringValue($this->rowValue($row, 'state'), 'Commercial order state')
                !== CommercialOrderState::Pending->value) {
                throw new InvalidArgumentException('Commercial order is not eligible to fail.');
            }
            $snapshot = ['order_id' => $this->stringValue($this->rowValue($row, 'id'), 'Commercial order identity'),
                'failure_reference' => $evidence->failureReference, 'state' => CommercialOrderState::Failed->value,
                'revision' => $expectedRevision + 1];

            return $this->applyTransition($row, $expectedRevision, CommercialOrderState::Failed, $actor, $reason,
                $evidence->failureReference, $snapshot);
        }, 3);
    }

    private function failureBinding(object $row): CommercialOrderFailureBinding
    {
        $this->assertAcceptedTermsIntegrity($row);
        $effectiveAt = $this->rowValue($row, 'effective_at');
        $expiresAt = $this->rowValue($row, 'expires_at');

        return new CommercialOrderFailureBinding(
            $this->stringValue($this->rowValue($row, 'id'), 'Commercial order identity'),
            $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial order context'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial order account'),
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Commercial order subject'),
            $this->stringValue($this->rowValue($row, 'operation_reference'), 'Commercial order operation'),
            $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'), 'Commercial order terms'),
            $this->stringValue($this->rowValue($row, 'state'), 'Commercial order state'),
            $this->integerValue($this->rowValue($row, 'revision')),
            $effectiveAt === null ? null : $this->stringValue($effectiveAt, 'Commercial order schedule'),
            $expiresAt === null ? null : $this->stringValue($expiresAt, 'Commercial order schedule'),
        );
    }

    public function complete(CanonicalIdentifier $order, int $expectedRevision,
        CommercialOrderExecutionEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);

        $execution = app(ExecutionTransaction::class);
        $revision = $execution->execute(
            'commercial',
            'commercial.order.complete',
            'order:'.$order->value,
            'revision:'.$expectedRevision,
            hash('sha256', json_encode([
                $order->value, $expectedRevision, $evidence->operationReference,
                $evidence->termsFingerprint, $evidence->resultReference,
            ], JSON_THROW_ON_ERROR)),
            $actor->value,
            function (string $attempt) use ($order, $expectedRevision, $evidence, $actor, $reason, $execution): string {
                [$revision, $completedNow] = $this->completeOrder($order, $expectedRevision, $evidence, $actor, $reason);
                if ($completedNow) {
                    $execution->recordEvent($attempt, CommercialEventContracts::ORDER_COMPLETED, 'commercial', [
                        'order_id' => $order->value,
                        'operation_reference' => $evidence->operationReference,
                        'result_reference' => $evidence->resultReference,
                    ]);
                }

                return (string) $revision;
            },
            onCommittedReplay: function () use ($order, $expectedRevision, $evidence, $actor, $reason): void {
                [$revision, $completedNow] = $this->completeOrder($order, $expectedRevision, $evidence, $actor, $reason);
                if ($completedNow || $revision !== $expectedRevision + 1) {
                    throw new InvalidArgumentException('Commercial order completion replay is unavailable.');
                }
            },
        );

        return (int) $revision;
    }

    /** @return array{int,bool} */
    private function completeOrder(CanonicalIdentifier $order, int $expectedRevision,
        CommercialOrderExecutionEvidence $evidence, CanonicalIdentifier $actor, string $reason): array
    {
        return DB::transaction(function () use ($order, $expectedRevision, $evidence, $actor, $reason): array {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_orders')->where('id', $order->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Commercial order is unavailable for transition.');
            }
            $this->assertAcceptedTermsIntegrity($row);
            $revision = $this->integerValue($this->rowValue($row, 'revision'));
            $state = $this->stringValue($this->rowValue($row, 'state'), 'Commercial order state');
            if ($state === CommercialOrderState::Completed->value) {
                if ($revision === $expectedRevision + 1
                    && $this->stringValue($this->rowValue($row, 'operation_reference'), 'Commercial order operation')
                        === $evidence->operationReference
                    && $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'), 'Commercial order terms')
                        === $evidence->termsFingerprint
                    && $this->rowValue($row, 'terminal_evidence_reference') === $evidence->resultReference) {
                    $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial order identity');
                    $this->authority->verify('commercial_orders.transition', $actor,
                        ['order_id' => $id, 'state' => CommercialOrderState::Completed->value, 'revision' => $revision],
                        ['order_id' => $id, 'operation_reference' => $evidence->operationReference,
                            'result_reference' => $evidence->resultReference,
                            'state' => CommercialOrderState::Completed->value, 'revision' => $revision],
                        $reason);

                    return [$revision, false];
                }
                throw new InvalidArgumentException('Commercial order completion replay conflicts.');
            }
            if ($revision !== $expectedRevision) {
                throw new InvalidArgumentException('Commercial order is unavailable for transition.');
            }
            if ($this->stringValue($this->rowValue($row, 'state'), 'Commercial order state')
                    !== CommercialOrderState::Pending->value
                || $this->stringValue($this->rowValue($row, 'operation_reference'), 'Commercial order operation')
                    !== $evidence->operationReference
                || $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'), 'Commercial order terms')
                    !== $evidence->termsFingerprint) {
                throw new InvalidArgumentException('Commercial order execution evidence is unavailable.');
            }
            if (! in_array($evidence->operationReference, [
                'subscription.cancellation',
                'subscription.upgrade',
                'subscription.downgrade',
                'purchased_addon.cancellation',
            ], true)) {
                throw new InvalidArgumentException('Commercial order execution handler is unavailable.');
            }
            $now = CarbonImmutable::now();
            $start = $this->schedule($row, 'effective_at');
            $expiry = $this->schedule($row, 'expires_at');
            if (($start !== null && $now < $start) || ($expiry !== null && $now >= $expiry)) {
                throw new InvalidArgumentException('Commercial order is outside its execution window.');
            }
            $snapshot = ['order_id' => $this->stringValue($this->rowValue($row, 'id'), 'Commercial order identity'),
                'operation_reference' => $evidence->operationReference, 'result_reference' => $evidence->resultReference,
                'accepted_terms_fingerprint' => $evidence->termsFingerprint,
                'state' => CommercialOrderState::Completed->value, 'revision' => $expectedRevision + 1];

            if ($evidence->operationReference === 'subscription.cancellation') {
                $snapshot['cancelled_subscription_id'] = $this->cancelSubscription($row, $actor, $reason);
            } elseif ($evidence->operationReference === 'subscription.upgrade') {
                $snapshot['upgraded_subscription_id'] = $this->executeSubscriptionUpgrade($row, $evidence, $actor, $reason);
            } elseif ($evidence->operationReference === 'subscription.downgrade') {
                $snapshot['scheduled_subscription_id'] = $this->scheduleSubscriptionDowngrade($row, $actor, $reason);
            } else {
                $snapshot['cancelled_addon_id'] = $this->cancelPurchasedAddon($row, $actor, $reason);
            }

            return [$this->applyTransition($row, $expectedRevision, CommercialOrderState::Completed, $actor, $reason,
                $evidence->resultReference, $snapshot), true];
        }, 3);
    }

    /** Activate one exact scheduled downgrade only at its accepted next-term boundary. */
    public function activateScheduledSubscriptionDowngrade(
        CanonicalIdentifier $order,
        int $expectedRevision,
        string $activationConditionReference,
        string $activationEvidenceReference,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        if ($expectedRevision < 1) {
            throw new InvalidArgumentException('Scheduled commercial downgrade binding is unavailable.');
        }

        return DB::transaction(function () use (
            $order,
            $expectedRevision,
            $activationConditionReference,
            $activationEvidenceReference,
            $actor,
            $reason,
        ): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $orderRow = DB::table('commercial_orders')->where('id', $order->value)->lockForUpdate()->first();
            if ($orderRow === null) {
                throw new InvalidArgumentException('Scheduled commercial downgrade is unavailable.');
            }
            $this->assertAcceptedTermsIntegrity($orderRow);
            if ($this->integerValue($this->rowValue($orderRow, 'revision')) !== $expectedRevision
                || $this->stringValue($this->rowValue($orderRow, 'state'), 'Commercial order state')
                    !== CommercialOrderState::Completed->value
                || $this->stringValue($this->rowValue($orderRow, 'operation_reference'), 'Commercial order operation')
                    !== 'subscription.downgrade') {
                throw new InvalidArgumentException('Scheduled commercial downgrade is unavailable.');
            }
            $terms = json_decode($this->stringValue($this->rowValue($orderRow, 'accepted_terms'),
                'Commercial downgrade terms'), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($terms) || array_is_list($terms)
                || ($terms['change_type'] ?? null) !== CommercialSubscriptionChangeType::Downgrade->value
                || ! is_string($terms['current_subscription_id'] ?? null)
                || ! is_int($terms['source_revision'] ?? null) || $terms['source_revision'] < 1
                || ! is_string($terms['source_terms'] ?? null)
                || preg_match('/^[a-f0-9]{64}$/D', $terms['source_terms']) !== 1
                || ! is_array($terms['accepted_terms'] ?? null)
                || ! is_array($terms['replacement_subscription'] ?? null)
                || ! is_array($terms['capacity_bindings'] ?? null) || ! array_is_list($terms['capacity_bindings'])) {
                throw new InvalidArgumentException('Scheduled commercial downgrade terms are unavailable.');
            }
            $orderHistory = DB::table('commercial_order_history')->where('order_id', $order->value)
                ->where('revision', $expectedRevision)->where('state', CommercialOrderState::Completed->value)
                ->sharedLock()->first(['snapshot']);
            if ($orderHistory === null) {
                throw new InvalidArgumentException('Scheduled commercial downgrade history is unavailable.');
            }
            $historySnapshot = json_decode($this->stringValue($this->rowValue($orderHistory, 'snapshot'),
                'Scheduled commercial downgrade history'), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($historySnapshot) || array_is_list($historySnapshot)
                || ($historySnapshot['order_id'] ?? null) !== $order->value
                || ($historySnapshot['operation_reference'] ?? null) !== 'subscription.downgrade'
                || ($historySnapshot['accepted_terms_fingerprint'] ?? null)
                    !== $this->stringValue($this->rowValue($orderRow, 'accepted_terms_fingerprint'),
                        'Commercial order terms fingerprint')
                || ! is_string($historySnapshot['scheduled_subscription_id'] ?? null)) {
                throw new InvalidArgumentException('Scheduled commercial downgrade history is unavailable.');
            }
            try {
                $sourceId = CanonicalIdentifier::fromString($terms['current_subscription_id']);
                $replacementId = CanonicalIdentifier::fromString($historySnapshot['scheduled_subscription_id']);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Scheduled commercial downgrade identity is unavailable.',
                    previous: $exception);
            }
            $effectiveAt = $this->schedule($orderRow, 'effective_at');
            if ($effectiveAt === null || CarbonImmutable::now()->lt($effectiveAt)) {
                throw new InvalidArgumentException('Scheduled commercial downgrade is not yet effective.');
            }

            $source = DB::table('commercial_subscriptions')->where('id', $sourceId->value)->lockForUpdate()->first();
            $replacementRow = DB::table('commercial_subscriptions')->where('id', $replacementId->value)
                ->lockForUpdate()->first();
            $replacementState = $replacementRow === null
                ? null : CommercialSubscriptionState::tryFrom($this->stringValue(
                    $this->rowValue($replacementRow, 'state'), 'Commercial replacement state',
                ));
            $replacementRevision = $replacementRow === null
                ? 0 : $this->integerValue($this->rowValue($replacementRow, 'revision'));
            $replay = $replacementState === CommercialSubscriptionState::Active && $replacementRevision === 2;
            $pending = $replacementState === CommercialSubscriptionState::PendingActivation && $replacementRevision === 1;
            $replacementData = $terms['replacement_subscription'];
            if (! array_key_exists('effective_from', $replacementData)
                || ! is_string($replacementData['effective_from'])) {
                throw new InvalidArgumentException('Scheduled commercial replacement terms are unavailable.');
            }
            try {
                $replacement = new CommercialSubscriptionDefinition(
                    CommercialSubscriptionFamily::from($this->stringValue($replacementData['family'] ?? null,
                        'Commercial replacement family')),
                    $this->stringValue($replacementData['subject_reference'] ?? null, 'Commercial replacement subject'),
                    $this->stringValue($replacementData['commercial_account_reference'] ?? null,
                        'Commercial replacement account'),
                    $this->stringValue($replacementData['product_reference'] ?? null,
                        'Commercial replacement Product'),
                    $this->integerValue($replacementData['product_version'] ?? null),
                    is_array($replacementData['accepted_terms'] ?? null) ? $replacementData['accepted_terms'] : [],
                    new \DateTimeImmutable($replacementData['effective_from']),
                    is_string($replacementData['effective_until'] ?? null)
                        ? new \DateTimeImmutable($replacementData['effective_until']) : null,
                );
            } catch (\Throwable $exception) {
                throw new InvalidArgumentException('Scheduled commercial replacement terms are unavailable.',
                    previous: $exception);
            }
            if ($replacement->effectiveFrom->format('U.u') !== $effectiveAt->format('U.u')
                || ($terms['accepted_terms']['product_reference'] ?? null) !== $replacement->productReference
                || ($terms['accepted_terms']['product_version'] ?? null) !== $replacement->productVersion
                || $source === null || $replacementRow === null
                || ! ($replay || $pending)
                || $this->integerValue($this->rowValue($source, 'revision'))
                    !== $terms['source_revision'] + ($replay ? 1 : 0)
                || $this->stringValue($this->rowValue($source, 'accepted_terms_fingerprint'), 'Commercial source terms')
                    !== $terms['source_terms']
                || $this->stringValue($this->rowValue($source, 'state'), 'Commercial subscription state')
                    !== ($replay ? CommercialSubscriptionState::Expired->value : CommercialSubscriptionState::Active->value)
                || $this->stringValue($this->rowValue($source, 'subject_reference'), 'Commercial source subject')
                    !== $this->stringValue($this->rowValue($orderRow, 'subject_reference'), 'Commercial order subject')
                || $this->stringValue($this->rowValue($source, 'commercial_account_reference'), 'Commercial source account')
                    !== $this->stringValue($this->rowValue($orderRow, 'commercial_account_reference'),
                        'Commercial order account')
                || $replacement->family->value !== $this->stringValue(
                    $this->rowValue($source, 'family'), 'Commercial source family',
                )
                || $replacement->subjectReference !== $this->stringValue(
                    $this->rowValue($orderRow, 'subject_reference'), 'Commercial order subject',
                )
                || $replacement->commercialAccountReference !== $this->stringValue(
                    $this->rowValue($orderRow, 'commercial_account_reference'), 'Commercial order account',
                )
                || $this->stringValue($this->rowValue($replacementRow, 'replaces_subscription_id'),
                    'Commercial replacement source') !== $sourceId->value
                || $this->stringValue($this->rowValue($replacementRow, 'family'), 'Commercial replacement family')
                    !== $replacement->family->value
                || $this->stringValue($this->rowValue($replacementRow, 'subject_reference'),
                    'Commercial replacement subject') !== $replacement->subjectReference
                || $this->stringValue($this->rowValue($replacementRow, 'commercial_account_reference'),
                    'Commercial replacement account') !== $replacement->commercialAccountReference
                || $this->stringValue($this->rowValue($replacementRow, 'product_reference'),
                    'Commercial replacement Product') !== $replacement->productReference
                || $this->integerValue($this->rowValue($replacementRow, 'product_version'))
                    !== $replacement->productVersion
                || $this->stringValue($this->rowValue($replacementRow, 'accepted_terms_fingerprint'),
                    'Commercial replacement terms') !== $replacement->termsFingerprint()) {
                throw new InvalidArgumentException('Scheduled commercial downgrade source is unavailable.');
            }
            $capacityBindings = $this->capacityBindingsFromOrderTerms($terms['capacity_bindings']);
            if (! (new CommercialSubscriptionCapacityBindingStore)->matchesForSubscription(
                $replacementId,
                $replacement,
                $capacityBindings,
            )) {
                throw new InvalidArgumentException('Scheduled commercial downgrade Capacity binding is unavailable.');
            }
            $cutover = new CommercialSubscriptionReplacementCutoverBinding(
                $sourceId,
                $terms['source_revision'],
                $terms['source_terms'],
                $this->stringValue($this->rowValue($orderRow, 'accepted_terms_fingerprint'),
                    'Commercial order terms fingerprint'),
                CommercialSubscriptionChangeType::Downgrade,
            );
            $activation = new CommercialSubscriptionActivationBinding(
                $replacementId,
                1,
                $replacement,
                $actor,
                $activationConditionReference,
                $activationEvidenceReference,
                $cutover,
            );

            if ($replay) {
                $activationHistory = DB::table('commercial_subscription_history')
                    ->where('subscription_id', $replacementId->value)->where('revision', 2)
                    ->where('from_state', CommercialSubscriptionState::PendingActivation->value)
                    ->where('to_state', CommercialSubscriptionState::Active->value)
                    ->where('actor_reference', $actor->value)->sharedLock()->first(['snapshot']);
                $sourceHistory = DB::table('commercial_subscription_history')
                    ->where('subscription_id', $sourceId->value)->where('revision', $terms['source_revision'] + 1)
                    ->where('from_state', CommercialSubscriptionState::Active->value)
                    ->where('to_state', CommercialSubscriptionState::Expired->value)
                    ->where('actor_reference', $actor->value)->sharedLock()->first(['snapshot']);
                if ($activationHistory === null || $sourceHistory === null) {
                    throw new InvalidArgumentException('Scheduled commercial downgrade replay conflicts.');
                }
                $activationSnapshot = json_decode($this->stringValue($this->rowValue($activationHistory, 'snapshot'),
                    'Commercial replacement activation history'), true, 512, JSON_THROW_ON_ERROR);
                $sourceSnapshot = json_decode($this->stringValue($this->rowValue($sourceHistory, 'snapshot'),
                    'Commercial source cutover history'), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($activationSnapshot) || array_is_list($activationSnapshot)
                    || ($activationSnapshot['activation_evidence'] ?? null) !== $activation->toArray()
                    || ! is_array($sourceSnapshot) || array_is_list($sourceSnapshot)
                    || ($sourceSnapshot['event'] ?? null) !== 'scheduled_replacement_cutover'
                    || ($sourceSnapshot['replacement_subscription_id'] ?? null) !== $replacementId->value
                    || ($sourceSnapshot['change_order_terms_fingerprint'] ?? null) !== $cutover->orderTermsFingerprint
                    || ($sourceSnapshot['change_type'] ?? null) !== CommercialSubscriptionChangeType::Downgrade->value) {
                    throw new InvalidArgumentException('Scheduled commercial downgrade replay conflicts.');
                }
                $this->authority->verify('commercial_subscriptions.transition', $actor, [
                    'subscription_id' => $replacementId->value,
                    'state' => CommercialSubscriptionState::Active->value,
                    'revision' => 2,
                ], [
                    'subscription_id' => $replacementId->value,
                    'state' => CommercialSubscriptionState::Active->value,
                    'revision' => 2,
                    'order_id' => $order->value,
                    'order_terms_fingerprint' => $cutover->orderTermsFingerprint,
                    'activation_evidence' => $activation->toArray(),
                    'replay' => true,
                ], $reason);

                return $replacementId;
            }

            $subscriptionStore = new CommercialSubscriptionStore($this->authority,
                activationVerifier: $this->activationVerifier);
            $subscriptionStore->transition($replacementId, 1, CommercialSubscriptionState::Active,
                $actor, $reason, activationEvidence: $activation);

            return $replacementId;
        }, 3);
    }

    /** Activate one accepted immediate replacement only after its exact activation evidence verifies. */
    private function executeSubscriptionUpgrade(
        object $order,
        CommercialOrderExecutionEvidence $evidence,
        CanonicalIdentifier $actor,
        string $reason,
    ): string {
        if ($evidence->activationConditionReference === null || $evidence->activationEvidenceReference === null) {
            throw new InvalidArgumentException('Commercial subscription activation evidence is unavailable.');
        }
        $terms = json_decode($this->stringValue($this->rowValue($order, 'accepted_terms'), 'Commercial change terms'),
            true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($terms) || array_is_list($terms)
            || ($terms['change_type'] ?? null) !== CommercialSubscriptionChangeType::Upgrade->value
            || ! is_string($terms['current_subscription_id'] ?? null)
            || ! is_int($terms['source_revision'] ?? null) || $terms['source_revision'] < 1
            || ! is_string($terms['source_terms'] ?? null)
            || ! is_array($terms['accepted_terms'] ?? null)
            || ! is_array($terms['replacement_subscription'] ?? null)
            || ! array_key_exists('effective_from', $terms['replacement_subscription'])
            || $terms['replacement_subscription']['effective_from'] !== null
            || ! is_array($terms['capacity_bindings'] ?? null) || ! array_is_list($terms['capacity_bindings'])) {
            throw new InvalidArgumentException('Commercial upgrade evidence is unavailable.');
        }
        $replacementData = $terms['replacement_subscription'];
        if (($terms['accepted_terms']['product_reference'] ?? null) !== ($replacementData['product_reference'] ?? null)
            || ($terms['accepted_terms']['product_version'] ?? null) !== ($replacementData['product_version'] ?? null)) {
            throw new InvalidArgumentException('Commercial upgrade replacement terms are unavailable.');
        }
        try {
            $replacement = new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::from($this->stringValue($replacementData['family'] ?? null,
                    'Commercial replacement family')),
                $this->stringValue($replacementData['subject_reference'] ?? null, 'Commercial replacement subject'),
                $this->stringValue($replacementData['commercial_account_reference'] ?? null,
                    'Commercial replacement account'),
                $this->stringValue($replacementData['product_reference'] ?? null, 'Commercial replacement Product'),
                $this->integerValue($replacementData['product_version'] ?? null),
                is_array($replacementData['accepted_terms'] ?? null) ? $replacementData['accepted_terms'] : [],
                CarbonImmutable::now()->toDateTimeImmutable(),
                is_string($replacementData['effective_until'] ?? null)
                    ? new \DateTimeImmutable($replacementData['effective_until']) : null,
            );
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Commercial upgrade replacement terms are unavailable.',
                previous: $exception);
        }
        $capacityBindings = $this->capacityBindingsFromOrderTerms($terms['capacity_bindings']);
        $sourceId = CanonicalIdentifier::fromString($terms['current_subscription_id']);
        $source = DB::table('commercial_subscriptions')->where('id', $sourceId->value)->lockForUpdate()->first();
        if ($source === null
            || $this->integerValue($this->rowValue($source, 'revision')) !== $terms['source_revision']
            || $this->stringValue($this->rowValue($source, 'accepted_terms_fingerprint'), 'Commercial source terms')
                !== $terms['source_terms']
            || $this->stringValue($this->rowValue($source, 'subject_reference'), 'Commercial source subject')
                !== $this->stringValue($this->rowValue($order, 'subject_reference'), 'Commercial order subject')
            || $this->stringValue($this->rowValue($source, 'commercial_account_reference'), 'Commercial source account')
                !== $this->stringValue($this->rowValue($order, 'commercial_account_reference'),
                    'Commercial order account')) {
            throw new InvalidArgumentException('Commercial upgrade source is unavailable.');
        }

        return (new CommercialSubscriptionStore($this->authority, activationVerifier: $this->activationVerifier))
            ->replaceImmediately(
                $sourceId,
                $terms['source_revision'],
                $replacement,
                $capacityBindings,
                $actor,
                $reason,
                $this->stringValue($this->rowValue($order, 'accepted_terms_fingerprint'),
                    'Commercial order terms fingerprint'),
                $evidence->activationConditionReference,
                $evidence->activationEvidenceReference,
            )->value;
    }

    /** @param list<mixed> $bindingDataList
     * @return list<CommercialCapacityVersionBinding>
     */
    private function capacityBindingsFromOrderTerms(array $bindingDataList): array
    {
        $capacityBindings = [];
        try {
            foreach ($bindingDataList as $bindingData) {
                if (! is_array($bindingData)) {
                    throw new InvalidArgumentException('Commercial Capacity binding is unavailable.');
                }
                $capacityBindings[] = new CommercialCapacityVersionBinding(
                    $this->stringValue($bindingData['product_reference'] ?? null, 'Commercial Capacity Product'),
                    $this->integerValue($bindingData['product_version'] ?? null),
                    $this->stringValue($bindingData['capacity_reference'] ?? null, 'Commercial Capacity reference'),
                    $this->integerValue($bindingData['capacity_version'] ?? null),
                    CommercialCapacityKind::from($this->stringValue($bindingData['kind'] ?? null,
                        'Commercial Capacity kind')),
                    $this->stringValue($bindingData['reservation_reference'] ?? null,
                        'Commercial Capacity reservation'),
                    $this->stringValue($bindingData['definition_fingerprint'] ?? null,
                        'Commercial Capacity definition'),
                );
            }
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Commercial Capacity bindings are unavailable.', previous: $exception);
        }

        return $capacityBindings;
    }

    /** Persist the accepted next-cycle replacement; activation remains separately evidence-gated. */
    private function scheduleSubscriptionDowngrade(
        object $order,
        CanonicalIdentifier $actor,
        string $reason,
    ): string {
        $terms = json_decode($this->stringValue($this->rowValue($order, 'accepted_terms'), 'Commercial change terms'),
            true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($terms) || array_is_list($terms)
            || ($terms['change_type'] ?? null) !== CommercialSubscriptionChangeType::Downgrade->value
            || ! is_string($terms['current_subscription_id'] ?? null)
            || ! is_int($terms['source_revision'] ?? null) || $terms['source_revision'] < 1
            || ! is_string($terms['source_terms'] ?? null)
            || ! is_array($terms['accepted_terms'] ?? null)
            || ! is_array($terms['replacement_subscription'] ?? null)
            || ! is_array($terms['capacity_bindings'] ?? null) || ! array_is_list($terms['capacity_bindings'])) {
            throw new InvalidArgumentException('Commercial downgrade evidence is unavailable.');
        }
        $capacityBindings = $this->capacityBindingsFromOrderTerms($terms['capacity_bindings']);
        $replacementData = $terms['replacement_subscription'];
        try {
            $replacement = new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::from($this->stringValue($replacementData['family'] ?? null,
                    'Commercial replacement family')),
                $this->stringValue($replacementData['subject_reference'] ?? null, 'Commercial replacement subject'),
                $this->stringValue($replacementData['commercial_account_reference'] ?? null,
                    'Commercial replacement account'),
                $this->stringValue($replacementData['product_reference'] ?? null, 'Commercial replacement Product'),
                $this->integerValue($replacementData['product_version'] ?? null),
                is_array($replacementData['accepted_terms'] ?? null) ? $replacementData['accepted_terms'] : [],
                new \DateTimeImmutable($this->stringValue($replacementData['effective_from'] ?? null,
                    'Commercial replacement schedule')),
                is_string($replacementData['effective_until'] ?? null)
                    ? new \DateTimeImmutable($replacementData['effective_until']) : null,
            );
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Commercial downgrade replacement terms are unavailable.',
                previous: $exception);
        }
        $sourceId = CanonicalIdentifier::fromString($terms['current_subscription_id']);
        $source = DB::table('commercial_subscriptions')->where('id', $sourceId->value)->lockForUpdate()->first();
        $orderEffectiveAt = $this->schedule($order, 'effective_at');
        if ($source === null
            || $this->integerValue($this->rowValue($source, 'revision')) !== $terms['source_revision']
            || $this->stringValue($this->rowValue($source, 'accepted_terms_fingerprint'), 'Commercial source terms')
                !== $terms['source_terms']
            || $replacement->family->value !== $this->stringValue($this->rowValue($source, 'family'),
                'Commercial source family')
            || $replacement->subjectReference !== $this->stringValue($this->rowValue($source, 'subject_reference'),
                'Commercial source subject')
            || $replacement->commercialAccountReference !== $this->stringValue(
                $this->rowValue($source, 'commercial_account_reference'), 'Commercial source account',
            )
            || $replacement->effectiveFrom != $orderEffectiveAt
            || $replacement->effectiveFrom < new \DateTimeImmutable($this->stringValue(
                $this->rowValue($source, 'effective_until'), 'Commercial source term end',
            ))) {
            throw new InvalidArgumentException('Commercial downgrade source or schedule is unavailable.');
        }
        $this->assertAcceptedTermsIntegrity($source);

        return (new CommercialSubscriptionStore($this->authority))->scheduleRenewal(
            new CommercialSubscriptionRenewalDefinition($sourceId, $replacement, $capacityBindings), $actor, $reason,
        )->value;
    }

    /** @return array<string,mixed> */
    public function snapshot(CanonicalIdentifier $order): array
    {
        $row = DB::table('commercial_orders')->where('id', $order->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial order is unavailable.');
        }

        return $this->snapshotFromRow($row);
    }

    private function transition(CanonicalIdentifier $order, int $expectedRevision,
        CommercialOrderState $target, CanonicalIdentifier $actor, string $reason): int
    {
        return DB::transaction(function () use ($order, $expectedRevision, $target, $actor, $reason): int {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $row = $this->lockOrder($order, $expectedRevision);
            $from = CommercialOrderState::from($this->stringValue($this->rowValue($row, 'state'), 'Commercial order state'));
            if (! (($from === CommercialOrderState::Draft
                    && in_array($target, [CommercialOrderState::Pending, CommercialOrderState::Cancelled], true))
                || ($from === CommercialOrderState::Pending && $target === CommercialOrderState::Cancelled))) {
                throw new InvalidArgumentException('Commercial order transition is unavailable.');
            }

            return $this->applyTransition($row, $expectedRevision, $target, $actor, $reason);
        }, 3);
    }

    /** @param array<string,mixed>|null $providedSnapshot */
    private function applyTransition(object $row, int $expectedRevision, CommercialOrderState $target,
        CanonicalIdentifier $actor, string $reason, ?string $terminalReference = null,
        ?array $providedSnapshot = null): int
    {
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial order identity');
        $next = $expectedRevision + 1;
        $snapshot = $providedSnapshot ?? ['order_id' => $id,
            'from_state' => $this->stringValue($this->rowValue($row, 'state'), 'Commercial order state'),
            'to_state' => $target->value, 'revision' => $next];
        $this->authority->verify('commercial_orders.transition', $actor,
            ['order_id' => $id, 'state' => $this->stringValue($this->rowValue($row, 'state'), 'Commercial order state'),
                'revision' => $expectedRevision], $snapshot, $reason);
        DB::table('commercial_orders')->where('id', $id)->update([
            'state' => $target->value, 'revision' => $next, 'terminal_evidence_reference' => $terminalReference,
            'actor_reference' => $actor->value, 'reason' => $reason, 'updated_at' => now(),
        ]);
        $this->history($id, $next, $target, $actor, $reason, $snapshot);

        return $next;
    }

    /** Group 11.09. Both authority checks and both histories share one transaction. */
    private function cancelSubscription(object $order, CanonicalIdentifier $actor, string $reason): string
    {
        $terms = json_decode($this->stringValue($this->rowValue($order, 'accepted_terms'), 'Commercial change terms'),
            true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($terms) || ($terms['change_type'] ?? null) !== CommercialSubscriptionChangeType::Cancellation->value
            || ! is_string($terms['current_subscription_id'] ?? null) || ! is_int($terms['source_revision'] ?? null)
            || ! is_string($terms['source_terms'] ?? null) || ! is_array($terms['accepted_terms'] ?? null)
            || $terms['accepted_terms'] === []) {
            throw new InvalidArgumentException('Commercial cancellation evidence is unavailable.');
        }
        $id = CanonicalIdentifier::fromString($terms['current_subscription_id']);
        $current = DB::table('commercial_subscriptions')->where('id', $id->value)->lockForUpdate()->first();
        $effective = $this->schedule($order, 'effective_at');
        if ($current === null || $effective === null || $current->subject_reference !== $this->rowValue($order, 'subject_reference')
            || $current->commercial_account_reference !== $this->rowValue($order, 'commercial_account_reference')
            || $current->accepted_terms_fingerprint !== $terms['source_terms']
            || ($current->effective_until !== null && $effective < $this->schedule($current, 'effective_until'))
            || ! DB::table('commercial_accounts')->where('stable_reference', $this->rowValue($order, 'commercial_account_reference'))
                ->where('provider_context_reference', $this->rowValue($order, 'context_reference'))->exists()) {
            throw new InvalidArgumentException('Commercial cancellation source is unavailable.');
        }
        $cancellationBinding = new CommercialSubscriptionCancellationBinding(
            CanonicalIdentifier::fromString($this->stringValue($this->rowValue($order, 'id'), 'Commercial order identity')),
            $this->integerValue($this->rowValue($order, 'revision')),
            $this->stringValue($this->rowValue($order, 'accepted_terms_fingerprint'), 'Commercial order terms'),
        );
        (new CommercialSubscriptionStore($this->authority))->transition(
            $id,
            $terms['source_revision'],
            CommercialSubscriptionState::Cancelled,
            $actor,
            $reason,
            cancellationEvidence: $cancellationBinding,
        );

        return $id->value;
    }

    /** Group 11.05. Cut over only the exact accepted Add-on at its term boundary. */
    private function cancelPurchasedAddon(object $order, CanonicalIdentifier $actor, string $reason): string
    {
        $terms = json_decode($this->stringValue($this->rowValue($order, 'accepted_terms'), 'Commercial change terms'),
            true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($terms) || array_is_list($terms)
            || ($terms['change_type'] ?? null) !== 'purchased_addon_cancellation'
            || ! is_string($terms['current_addon_id'] ?? null)
            || ! is_int($terms['source_revision'] ?? null) || $terms['source_revision'] < 1
            || ! is_string($terms['source_terms'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $terms['source_terms']) !== 1) {
            throw new InvalidArgumentException('Purchased Add-on cancellation evidence is unavailable.');
        }
        $termKeys = array_keys($terms);
        sort($termKeys);
        if ($termKeys !== ['change_type', 'current_addon_id', 'source_revision', 'source_terms']) {
            throw new InvalidArgumentException('Purchased Add-on cancellation evidence is unavailable.');
        }
        try {
            $addonId = CanonicalIdentifier::fromString($terms['current_addon_id']);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Purchased Add-on cancellation evidence is unavailable.',
                previous: $exception);
        }
        $addon = DB::table('commercial_purchased_addons')->where('id', $addonId->value)->lockForUpdate()->first();
        $effectiveAt = $this->schedule($order, 'effective_at');
        if ($addon === null || $effectiveAt === null
            || $this->stringValue($this->rowValue($addon, 'subject_reference'), 'Purchased Add-on subject')
                !== $this->stringValue($this->rowValue($order, 'subject_reference'), 'Commercial order subject')
            || $this->stringValue($this->rowValue($addon, 'commercial_account_reference'), 'Purchased Add-on account')
                !== $this->stringValue($this->rowValue($order, 'commercial_account_reference'), 'Commercial order account')
            || $this->integerValue($this->rowValue($addon, 'revision')) !== $terms['source_revision']
            || $this->stringValue($this->rowValue($addon, 'accepted_terms_fingerprint'), 'Purchased Add-on terms')
                !== $terms['source_terms']) {
            throw new InvalidArgumentException('Purchased Add-on cancellation source is unavailable.');
        }
        $state = CommercialAddonState::tryFrom($this->stringValue($this->rowValue($addon, 'state'),
            'Purchased Add-on state'));
        $effectiveUntilValue = $this->rowValue($addon, 'effective_until');
        if (! in_array($state, [CommercialAddonState::Active, CommercialAddonState::Suspended], true)
            || ! is_string($effectiveUntilValue) || $effectiveUntilValue === ''
            || ! $effectiveAt->equalTo(CarbonImmutable::parse($effectiveUntilValue))
            || ! DB::table('commercial_accounts')->where('stable_reference', $this->rowValue($order,
                'commercial_account_reference'))->where('provider_context_reference', $this->rowValue($order,
                    'context_reference'))->exists()) {
            throw new InvalidArgumentException('Purchased Add-on cancellation source is unavailable.');
        }

        (new CommercialPurchasedAddonStore($this->authority))->transition($addonId, $terms['source_revision'],
            CommercialAddonState::Cancelled, $actor, $reason);

        return $addonId->value;
    }

    private function schedule(object $row, string $field): ?CarbonImmutable
    {
        $value = $this->rowValue($row, $field);

        return $value === null ? null : CarbonImmutable::parse($this->stringValue($value, 'Commercial order schedule'));
    }

    private function lockOrder(CanonicalIdentifier $order, int $expectedRevision): object
    {
        $row = DB::table('commercial_orders')->where('id', $order->value)->lockForUpdate()->first();
        if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
            throw new InvalidArgumentException('Commercial order is unavailable for transition.');
        }
        $this->assertAcceptedTermsIntegrity($row);

        return $row;
    }

    private function assertAcceptedTermsIntegrity(object $row): void
    {
        $encoded = $this->stringValue($this->rowValue($row, 'accepted_terms'), 'Commercial order accepted terms');
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial order accepted terms are unavailable.', previous: $exception);
        }
        if (! is_array($terms) || $terms === []) {
            throw new InvalidArgumentException('Commercial order accepted terms are unavailable.');
        }
        $acceptedTerms = [];
        foreach ($terms as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial order accepted terms are unavailable.');
            }
            $acceptedTerms[$key] = $value;
        }
        $effectiveAt = $this->schedule($row, 'effective_at');
        $expiresAt = $this->schedule($row, 'expires_at');
        $definition = new CommercialOrderDefinition(
            $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial order context'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial order account'),
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Commercial order subject'),
            $this->stringValue($this->rowValue($row, 'operation_reference'), 'Commercial order operation'),
            $acceptedTerms,
            $effectiveAt?->toDateTimeImmutable(),
            $expiresAt?->toDateTimeImmutable(),
            $this->stringValue($this->rowValue($row, 'idempotency_key'), 'Commercial order idempotency key'),
        );
        $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'), 'Commercial order terms');
        if (! hash_equals($fingerprint, $definition->termsFingerprint)) {
            throw new InvalidArgumentException('Commercial order accepted terms integrity check failed.');
        }
    }

    /** @return array<string,mixed> */
    private function snapshotFromDefinition(string $id, CommercialOrderDefinition $definition,
        CommercialOrderState $state, int $revision): array
    {
        return ['order_id' => $id, 'context_reference' => $definition->contextReference,
            'commercial_account_reference' => $definition->commercialAccountReference,
            'subject_reference' => $definition->subjectReference, 'operation_reference' => $definition->operationReference,
            'accepted_terms_fingerprint' => $definition->termsFingerprint, 'effective_at' => $definition->effectiveAt?->format('Y-m-d\TH:i:s.uP'),
            'expires_at' => $definition->expiresAt?->format('Y-m-d\TH:i:s.uP'), 'state' => $state->value, 'revision' => $revision];
    }

    /** @return array<string,mixed> */
    private function snapshotFromRow(object $row): array
    {
        $this->assertAcceptedTermsIntegrity($row);

        return ['order_id' => $this->stringValue($this->rowValue($row, 'id'), 'Commercial order identity'),
            'context_reference' => $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial order context'),
            'commercial_account_reference' => $this->stringValue($this->rowValue($row, 'commercial_account_reference'),
                'Commercial order account'), 'subject_reference' => $this->stringValue($this->rowValue($row, 'subject_reference'),
                    'Commercial order subject'), 'operation_reference' => $this->stringValue(
                        $this->rowValue($row, 'operation_reference'), 'Commercial order operation'),
            'accepted_terms_fingerprint' => $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
                'Commercial order terms'), 'state' => $this->stringValue($this->rowValue($row, 'state'), 'Commercial order state'),
            'effective_at' => $this->schedule($row, 'effective_at')?->format('Y-m-d\\TH:i:s.uP'),
            'expires_at' => $this->schedule($row, 'expires_at')?->format('Y-m-d\\TH:i:s.uP'),
            'revision' => $this->integerValue($this->rowValue($row, 'revision'))];
    }

    /** @param array<string,mixed> $snapshot */
    private function history(string $id, int $revision, CommercialOrderState $state,
        CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        DB::table('commercial_order_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'order_id' => $id, 'revision' => $revision,
            'state' => $state->value, 'actor_reference' => $actor->value, 'reason' => $reason,
            'snapshot' => $this->encode($snapshot), 'recorded_at' => now(),
        ]);
    }

    /** @param array<array-key,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial order snapshot is unavailable.', previous: $exception);
        }
    }

    private function lock(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || preg_match('//u', $reason) !== 1
            || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Commercial order reason is unavailable.');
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
}
