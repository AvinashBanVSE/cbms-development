<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/**
 * Persists non-serving subscription terms and their bounded lifecycle.
 *
 * Payment, trial eligibility, capacity reservation and entitlement
 * resolution remain owning operations and must be verified before a caller
 * requests an operational transition.
 */
final readonly class CommercialSubscriptionStore
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CommercialTrialRepeatEligibilityEvidenceVerifier $trialRepeatVerifier = new FailClosedCommercialTrialRepeatEligibilityEvidenceVerifier,
        private CommercialTrialConversionAcceptanceEvidenceVerifier $trialConversionVerifier = new FailClosedCommercialTrialConversionAcceptanceEvidenceVerifier,
        private CommercialSubscriptionActivationEvidenceVerifier $activationVerifier = new FailClosedCommercialSubscriptionActivationEvidenceVerifier,
        private CommercialSubscriptionRestorationEligibilityEvidenceVerifier $restorationVerifier = new FailClosedCommercialSubscriptionRestorationEligibilityEvidenceVerifier,
        private CommercialTrialConversionCapacityEvidenceVerifier $trialConversionCapacityVerifier = new FailClosedCommercialTrialConversionCapacityEvidenceVerifier,
        private CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier $providerMigrationVerifier = new FailClosedCommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier,
        private CommercialSubscriptionProviderMigrationCutoverEvidenceVerifier $providerMigrationCutoverVerifier = new FailClosedCommercialSubscriptionProviderMigrationCutoverEvidenceVerifier,
    ) {}

    /** @param list<CommercialCapacityVersionBinding>|null $capacityBindings */
    public function createPending(
        CommercialSubscriptionDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
        ?array $capacityBindings = null,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($definition, $actor, $reason, $capacityBindings): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $this->lockSubject($definition);
            $this->assertCommercialAccount($definition->commercialAccountReference);
            $this->assertActivePublishedProduct($definition);

            $open = DB::table('commercial_subscriptions')
                ->where('family', $definition->family->value)
                ->where('subject_reference', $definition->subjectReference)
                ->whereIn('state', array_map(
                    static fn (CommercialSubscriptionState $state): string => $state->value,
                    [CommercialSubscriptionState::PendingActivation, CommercialSubscriptionState::Trial,
                        CommercialSubscriptionState::Active, CommercialSubscriptionState::GracePeriod,
                        CommercialSubscriptionState::Suspended],
                ))->exists();
            if ($open) {
                throw new InvalidArgumentException('An open commercial subscription already exists for this subject.');
            }

            $id = CanonicalIdentifier::generate();
            $snapshot = $this->definitionSnapshot($id->value, $definition, CommercialSubscriptionState::PendingActivation, 1);
            $this->authority->verify('commercial_subscriptions.create', $actor, [], $snapshot, $reason);
            DB::table('commercial_subscriptions')->insert([
                'id' => $id->value,
                'family' => $definition->family->value,
                'subject_reference' => $definition->subjectReference,
                'commercial_account_reference' => $definition->commercialAccountReference,
                'product_reference' => $definition->productReference,
                'product_version' => $definition->productVersion,
                'accepted_terms' => $definition->canonicalTerms(),
                'accepted_terms_fingerprint' => $definition->termsFingerprint(),
                'effective_from' => $definition->effectiveFrom,
                'effective_until' => $definition->effectiveUntil,
                'replaces_subscription_id' => null,
                'state' => CommercialSubscriptionState::PendingActivation->value,
                'revision' => 1,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            (new CommercialSubscriptionCapacityBindingStore)->persistForSubscription($id, $definition, $capacityBindings);
            $this->history($id->value, 1, null, CommercialSubscriptionState::PendingActivation, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function transition(
        CanonicalIdentifier $subscription,
        int $expectedRevision,
        CommercialSubscriptionState $target,
        CanonicalIdentifier $actor,
        string $reason,
        ?CommercialSubscriptionActivationBinding $activationEvidence = null,
        ?CommercialSubscriptionCancellationBinding $cancellationEvidence = null,
    ): int {
        return DB::transaction(function () use (
            $subscription,
            $expectedRevision,
            $target,
            $actor,
            $reason,
            $activationEvidence,
            $cancellationEvidence,
        ): int {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $providerMigrationCutover = $activationEvidence?->providerMigrationCutover;
            if ($providerMigrationCutover !== null) {
                $sourceAccount = DB::table('commercial_subscriptions')
                    ->where('id', $providerMigrationCutover->sourceSubscription->value)
                    ->value('commercial_account_reference');
                if (! is_string($sourceAccount)
                    || $sourceAccount !== $providerMigrationCutover->sourceCommercialAccountReference) {
                    throw new InvalidArgumentException('Commercial provider migration source account is unavailable.');
                }
                $this->lockSubject($activationEvidence->acceptedSubscription);
                $accounts = [$sourceAccount, $providerMigrationCutover->targetCommercialAccountReference];
                sort($accounts, SORT_STRING);
                foreach ($accounts as $account) {
                    CommercialEntitlementScopeLock::acquire(
                        $activationEvidence->acceptedSubscription->subjectReference,
                        $account,
                    );
                }
            }
            $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->lockForUpdate()->first();
            if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
                throw new InvalidArgumentException('Commercial subscription is unavailable for transition.');
            }
            $acceptedTerms = $this->assertAcceptedTermsIntegrity($row);
            $from = CommercialSubscriptionState::from(
                $this->stringValue($this->rowValue($row, 'state'), 'Commercial subscription state'),
            );
            if (! $from->allowsTransitionTo($target)) {
                throw new InvalidArgumentException('Commercial subscription transition is unavailable.');
            }
            if ($activationEvidence !== null
                && ($from !== CommercialSubscriptionState::PendingActivation || $target !== CommercialSubscriptionState::Active)) {
                throw new InvalidArgumentException('Commercial subscription activation evidence is not applicable.');
            }
            if ($cancellationEvidence !== null && $target !== CommercialSubscriptionState::Cancelled) {
                throw new InvalidArgumentException('Commercial subscription cancellation evidence is not applicable.');
            }
            if ($from === CommercialSubscriptionState::PendingActivation && $target === CommercialSubscriptionState::Active) {
                $effectiveFrom = $this->rowValue($row, 'effective_from');
                $effectiveUntil = $this->rowValue($row, 'effective_until');
                $now = CarbonImmutable::now();
                if (! is_string($effectiveFrom) || $now->lt(CarbonImmutable::parse($effectiveFrom))
                    || ($effectiveUntil !== null && (! is_string($effectiveUntil)
                        || $now->gte(CarbonImmutable::parse($effectiveUntil))))) {
                    throw new InvalidArgumentException('Commercial subscription term is not currently valid.');
                }
                if ($activationEvidence === null) {
                    throw new InvalidArgumentException('Commercial subscription activation evidence is required.');
                }
                $this->assertActivationBinding($row, $acceptedTerms, $expectedRevision, $actor, $activationEvidence);
                $this->activationVerifier->verify($activationEvidence);
                $sourceIdValue = $this->rowValue($row, 'replaces_subscription_id');
                if (is_string($sourceIdValue)) {
                    $replacement = new CommercialSubscriptionDefinition(
                        CommercialSubscriptionFamily::from($this->stringValue(
                            $this->rowValue($row, 'family'), 'Commercial subscription family',
                        )),
                        $this->stringValue($this->rowValue($row, 'subject_reference'), 'Commercial subscription subject'),
                        $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account'),
                        $this->stringValue($this->rowValue($row, 'product_reference'), 'Commercial subscription Product'),
                        $this->integerValue($this->rowValue($row, 'product_version')),
                        $acceptedTerms,
                        new \DateTimeImmutable($this->stringValue(
                            $this->rowValue($row, 'effective_from'), 'Commercial subscription effective start',
                        )),
                        is_string($this->rowValue($row, 'effective_until'))
                            ? new \DateTimeImmutable($this->rowValue($row, 'effective_until')) : null,
                    );
                    $this->assertActivePublishedProduct($replacement, false);
                    $this->assertRenewalAddonCompatibility($replacement, $sourceIdValue);
                    (new CommercialSubscriptionCapacityBindingStore)->assertPersistedForSubscription(
                        $subscription,
                        $replacement,
                    );
                }
            }
            $cancellationBinding = null;
            if ($target === CommercialSubscriptionState::Cancelled) {
                if ($cancellationEvidence === null) {
                    throw new InvalidArgumentException('Commercial subscription cancellation evidence is required.');
                }
                $cancellationBinding = $this->assertCancellationBinding($row, $expectedRevision, $cancellationEvidence);
            }
            if ($from === CommercialSubscriptionState::Trial && $target === CommercialSubscriptionState::Active) {
                throw new InvalidArgumentException(
                    'Trial conversion requires separately accepted terms and verified activation conditions.',
                );
            }
            $rowId = $this->stringValue($this->rowValue($row, 'id'), 'Commercial subscription identity');
            $suspendedFrom = null;
            $restorationBinding = null;
            if ($from === CommercialSubscriptionState::Suspended
                && in_array($target, [CommercialSubscriptionState::Trial, CommercialSubscriptionState::Active,
                    CommercialSubscriptionState::GracePeriod], true)) {
                $previous = DB::table('commercial_subscription_history')->where('subscription_id', $rowId)
                    ->where('revision', $expectedRevision)->where('to_state', CommercialSubscriptionState::Suspended->value)
                    ->value('from_state');
                $suspendedFrom = is_string($previous) ? CommercialSubscriptionState::tryFrom($previous) : null;
                if ($suspendedFrom !== $target) {
                    throw new InvalidArgumentException('Commercial subscription restoration must retain its prior state.');
                }
            }
            if ($from === CommercialSubscriptionState::Suspended && $suspendedFrom === $target) {
                $restorationBinding = new CommercialSubscriptionRestorationBinding(
                    $subscription,
                    $expectedRevision,
                    CommercialSubscriptionState::Suspended,
                    $suspendedFrom,
                    $target,
                    CommercialSubscriptionFamily::from($this->stringValue(
                        $this->rowValue($row, 'family'), 'Commercial subscription family',
                    )),
                    $this->stringValue($this->rowValue($row, 'subject_reference'), 'Commercial subscription subject'),
                    $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account'),
                    $this->stringValue($this->rowValue($row, 'product_reference'), 'Commercial subscription Product'),
                    $this->integerValue($this->rowValue($row, 'product_version')),
                    $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
                        'Commercial subscription terms fingerprint'),
                    CommercialInstant::encode(new \DateTimeImmutable($this->stringValue(
                        $this->rowValue($row, 'effective_from'), 'Commercial subscription effective start',
                    ))),
                    is_string($this->rowValue($row, 'effective_until'))
                        ? CommercialInstant::encode(new \DateTimeImmutable($this->rowValue($row, 'effective_until'))) : null,
                    $this->stringValue($this->rowValue($row, 'reason'), 'Commercial subscription suspension reason'),
                    $actor,
                );
                $this->restorationVerifier->verify($restorationBinding);
            }
            if ($target === CommercialSubscriptionState::Trial) {
                [$product, $productVersionId] = $this->publishedProduct($row);
                (new CommercialTrialEntitlementValidator)->assertEligible($acceptedTerms, $product, $productVersionId);
                // 11.07–08: restoration resumes the same finite Trial, never a new award.
                if ($from === CommercialSubscriptionState::Suspended) {
                    if ($suspendedFrom !== CommercialSubscriptionState::Trial) {
                        throw new InvalidArgumentException('Commercial trial restoration is unavailable.');
                    }
                } else {
                    (new CommercialTrialEligibilityGuard($this->trialRepeatVerifier))->assertCanActivate(
                        CommercialSubscriptionFamily::from($this->stringValue($this->rowValue($row, 'family'),
                            'Commercial subscription family')),
                        $this->stringValue($this->rowValue($row, 'subject_reference'),
                            'Commercial subscription subject'),
                        $rowId,
                        $acceptedTerms,
                        $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
                            'Commercial subscription terms fingerprint'),
                    );
                }
                $start = $this->rowValue($row, 'effective_from');
                $end = $this->rowValue($row, 'effective_until');
                $now = CarbonImmutable::now();
                if (! is_string($start) || ! is_string($end)
                    || $now->lt(CarbonImmutable::parse($start)) || $now->gte(CarbonImmutable::parse($end))) {
                    throw new InvalidArgumentException('Commercial trial term is unavailable.');
                }
                if ($from === CommercialSubscriptionState::PendingActivation) {
                    $this->expireReplacedSubscriptionAtCutover($row, $actor, $reason,
                        $activationEvidence?->replacementCutover, $activationEvidence?->providerMigrationCutover);
                }
            }
            if ($from === CommercialSubscriptionState::Suspended && $target === CommercialSubscriptionState::Active) {
                $start = $this->rowValue($row, 'effective_from');
                $end = $this->rowValue($row, 'effective_until');
                $now = CarbonImmutable::now();
                if (! is_string($start) || $now->lt(CarbonImmutable::parse($start))
                    || (is_string($end) && $now->gte(CarbonImmutable::parse($end))) || ($end !== null && ! is_string($end))) {
                    throw new InvalidArgumentException('Commercial subscription term is unavailable for restoration.');
                }
            }
            if ($target === CommercialSubscriptionState::GracePeriod) {
                $until = $this->rowValue($row, 'effective_until');
                $grace = CommercialGracePolicy::fromAcceptedTerms($acceptedTerms,
                    is_string($until) ? CommercialInstant::parse($until) : null);
                if ($grace === null || ! $grace->contains(CarbonImmutable::now())) {
                    throw new InvalidArgumentException('Commercial Grace terms are unavailable or outside their effective window.');
                }
                $fromTrial = $from === CommercialSubscriptionState::Trial;
                if ($from === CommercialSubscriptionState::Suspended) {
                    $fromTrial = DB::table('commercial_subscription_history')
                        ->where('subscription_id', $rowId)->where('revision', $expectedRevision)
                        ->where('from_state', CommercialSubscriptionState::Trial->value)
                        ->where('to_state', CommercialSubscriptionState::Suspended->value)->exists();
                }
                if ($fromTrial && ! $grace->trialGraceAllowed) {
                    throw new InvalidArgumentException('Trial Grace is not expressly supported by accepted terms.');
                }
            }
            if ($target === CommercialSubscriptionState::Expired) {
                $effectiveUntil = $this->rowValue($row, 'effective_until');
                if (! is_string($effectiveUntil) || CarbonImmutable::now()->lt(CarbonImmutable::parse($effectiveUntil))) {
                    throw new InvalidArgumentException('Commercial subscription validity has not expired.');
                }
            }
            if ($from === CommercialSubscriptionState::PendingActivation
                && $target === CommercialSubscriptionState::Active) {
                $this->expireReplacedSubscriptionAtCutover($row, $actor, $reason,
                    $activationEvidence?->replacementCutover, $activationEvidence?->providerMigrationCutover);
            }
            $next = $expectedRevision + 1;
            $after = $this->rowSnapshot($row, $target, $next);
            if ($activationEvidence !== null) {
                $after['activation_evidence'] = $activationEvidence->toArray();
            }
            if ($cancellationBinding !== null) {
                $after['cancellation_evidence'] = $cancellationBinding;
            }
            if ($restorationBinding !== null) {
                $after['restoration_evidence'] = $restorationBinding->toArray();
            }
            $before = $this->rowSnapshot($row, $from, $expectedRevision);
            $this->authority->verify('commercial_subscriptions.transition', $actor, $before, $after, $reason);
            DB::table('commercial_subscriptions')->where('id', $rowId)->update([
                'state' => $target->value,
                'revision' => $next,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'updated_at' => now(),
            ]);
            $this->history($rowId, $next, $from, $target, $actor, $reason, $after);

            return $next;
        }, 3);
    }

    private function expireReplacedSubscriptionAtCutover(
        object $replacement,
        CanonicalIdentifier $actor,
        string $reason,
        ?CommercialSubscriptionReplacementCutoverBinding $cutoverBinding = null,
        ?CommercialSubscriptionProviderMigrationCutoverBinding $migrationCutoverBinding = null,
    ): void {
        $replacementId = $this->stringValue($this->rowValue($replacement, 'id'), 'Commercial replacement identity');
        $sourceIdValue = $this->rowValue($replacement, 'replaces_subscription_id');
        if ($sourceIdValue === null) {
            return;
        }
        $sourceId = $this->stringValue($sourceIdValue, 'Commercial replacement source identity');
        $source = DB::table('commercial_subscriptions')->where('id', $sourceId)->lockForUpdate()->first();
        if ($source === null
            || $this->stringValue($this->rowValue($source, 'family'), 'Commercial subscription family')
                !== $this->stringValue($this->rowValue($replacement, 'family'), 'Commercial replacement family')
            || $this->stringValue($this->rowValue($source, 'subject_reference'), 'Commercial subscription subject')
                !== $this->stringValue($this->rowValue($replacement, 'subject_reference'), 'Commercial replacement subject')) {
            throw new InvalidArgumentException('Commercial subscription replacement source is unavailable.');
        }
        $sourceAccount = $this->stringValue($this->rowValue($source, 'commercial_account_reference'), 'Commercial account');
        $targetAccount = $this->stringValue($this->rowValue($replacement, 'commercial_account_reference'),
            'Commercial replacement account');
        if ($sourceAccount !== $targetAccount && $migrationCutoverBinding === null) {
            throw new InvalidArgumentException('Commercial subscription replacement source is unavailable.');
        }
        if ($migrationCutoverBinding !== null) {
            $this->assertProviderMigrationCutover($source, $replacement, $actor, $migrationCutoverBinding);
            $this->providerMigrationCutoverVerifier->verify($migrationCutoverBinding);
        }
        $this->assertAcceptedTermsIntegrity($source);
        $sourceState = CommercialSubscriptionState::from($this->stringValue(
            $this->rowValue($source, 'state'), 'Commercial subscription state',
        ));
        $effectiveUntil = $this->rowValue($source, 'effective_until');
        $now = CarbonImmutable::now();
        $replacementEffectiveFrom = CarbonImmutable::parse($this->stringValue(
            $this->rowValue($replacement, 'effective_from'), 'Commercial replacement effective time',
        ));
        $boundCutover = $cutoverBinding !== null
            && $cutoverBinding->sourceSubscription->value === $sourceId
            && $cutoverBinding->sourceRevision === $this->integerValue($this->rowValue($source, 'revision'))
            && hash_equals($cutoverBinding->sourceTermsFingerprint,
                $this->stringValue($this->rowValue($source, 'accepted_terms_fingerprint'), 'Commercial source terms'));
        if ($cutoverBinding !== null && ! $boundCutover) {
            throw new InvalidArgumentException('Commercial subscription replacement cutover binding is unavailable.');
        }
        $boundMigration = $migrationCutoverBinding !== null;
        $earlyUpgrade = $boundCutover
            && $cutoverBinding->changeType === CommercialSubscriptionChangeType::Upgrade
            && $now->gte($replacementEffectiveFrom);
        $authorizedMigrationCutover = $boundMigration && $now->gte($replacementEffectiveFrom);
        if ($sourceState === CommercialSubscriptionState::Expired) {
            if ((! is_string($effectiveUntil) && ! $earlyUpgrade && ! $authorizedMigrationCutover)
                || (is_string($effectiveUntil) && $now->lt(CarbonImmutable::parse($effectiveUntil))
                    && ! $earlyUpgrade && ! $authorizedMigrationCutover)) {
                throw new InvalidArgumentException('Commercial subscription replacement source has not reached cutover.');
            }

            return;
        }
        if (! $sourceState->allowsTransitionTo(CommercialSubscriptionState::Expired)
            || ((! is_string($effectiveUntil) || $now->lt(CarbonImmutable::parse($effectiveUntil)))
                && ! $earlyUpgrade && ! $authorizedMigrationCutover)) {
            throw new InvalidArgumentException('Commercial subscription replacement source has not reached cutover.');
        }

        $sourceRevision = $this->integerValue($this->rowValue($source, 'revision'));
        $nextRevision = $sourceRevision + 1;
        $before = $this->rowSnapshot($source, $sourceState, $sourceRevision);
        $after = $this->rowSnapshot($source, CommercialSubscriptionState::Expired, $nextRevision) + [
            'event' => $authorizedMigrationCutover ? 'provider_migration_cutover'
                : ($earlyUpgrade ? 'immediate_upgrade_cutover' : 'scheduled_replacement_cutover'),
            'replacement_subscription_id' => $replacementId,
            'replacement_terms_fingerprint' => $this->stringValue(
                $this->rowValue($replacement, 'accepted_terms_fingerprint'), 'Commercial replacement terms fingerprint',
            ),
            'effective_at' => CommercialInstant::encode(new \DateTimeImmutable($this->stringValue(
                $this->rowValue($replacement, 'effective_from'), 'Commercial replacement effective time',
            ))),
        ];
        if ($boundCutover) {
            $after['change_order_terms_fingerprint'] = $cutoverBinding->orderTermsFingerprint;
            $after['change_type'] = $cutoverBinding->changeType->value;
        }
        if ($migrationCutoverBinding !== null) {
            $after['provider_migration_cutover'] = $migrationCutoverBinding->toArray();
        }
        $this->authority->verify('commercial_subscriptions.transition', $actor, $before, $after, $reason);
        DB::table('commercial_subscriptions')->where('id', $sourceId)->update([
            'state' => CommercialSubscriptionState::Expired->value,
            'revision' => $nextRevision,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'updated_at' => now(),
        ]);
        $this->history($sourceId, $nextRevision, $sourceState, CommercialSubscriptionState::Expired,
            $actor, $reason, $after);
    }

    private function assertProviderMigrationCutover(
        object $source,
        object $target,
        CanonicalIdentifier $actor,
        CommercialSubscriptionProviderMigrationCutoverBinding $binding,
    ): void {
        $sourceId = $this->stringValue($this->rowValue($source, 'id'), 'Commercial migration source identity');
        $targetId = $this->stringValue($this->rowValue($target, 'id'), 'Commercial migration target identity');
        $sourceAccount = $this->stringValue($this->rowValue($source, 'commercial_account_reference'), 'Commercial source account');
        $targetAccount = $this->stringValue($this->rowValue($target, 'commercial_account_reference'), 'Commercial target account');
        $sourceFingerprint = $this->stringValue($this->rowValue($source, 'accepted_terms_fingerprint'),
            'Commercial source terms fingerprint');
        $targetFingerprint = $this->stringValue($this->rowValue($target, 'accepted_terms_fingerprint'),
            'Commercial target terms fingerprint');
        $history = DB::table('commercial_subscription_history')->where('subscription_id', $targetId)
            ->where('revision', 1)->where('to_state', CommercialSubscriptionState::PendingActivation->value)
            ->sharedLock()->first();
        if ($history === null) {
            throw new InvalidArgumentException('Commercial provider migration acceptance history is unavailable.');
        }
        $snapshot = $this->decodeTerms($this->stringValue($this->rowValue($history, 'snapshot'),
            'Commercial provider migration acceptance history'));
        $acceptance = $snapshot['provider_migration_acceptance'] ?? null;
        if (! is_array($acceptance)
            || $binding->sourceSubscription->value !== $sourceId
            || $binding->sourceRevision !== $this->integerValue($this->rowValue($source, 'revision'))
            || $binding->sourceCommercialAccountReference !== $sourceAccount
            || ! hash_equals($binding->sourceTermsFingerprint, $sourceFingerprint)
            || $binding->targetSubscription->value !== $targetId
            || $binding->targetRevision !== $this->integerValue($this->rowValue($target, 'revision'))
            || $binding->targetCommercialAccountReference !== $targetAccount
            || ! hash_equals($binding->targetTermsFingerprint, $targetFingerprint)
            || $binding->actor->value !== $actor->value
            || ! $this->sameInstant($this->rowValue($target, 'effective_from'), $binding->effectiveAt)
            || ($acceptance['source_subscription_id'] ?? null) !== $sourceId
            || ($acceptance['source_revision'] ?? null) !== $binding->sourceRevision
            || ($acceptance['source_commercial_account_reference'] ?? null) !== $sourceAccount
            || ($acceptance['source_terms_fingerprint'] ?? null) !== $sourceFingerprint
            || ($acceptance['target_commercial_account_reference'] ?? null) !== $targetAccount
            || ($acceptance['actor_reference'] ?? null) !== $binding->actor->value
            || ($acceptance['target_terms_fingerprint'] ?? null) !== $targetFingerprint
            || ($acceptance['acceptance_reference'] ?? null) !== $binding->acceptanceReference) {
            throw new InvalidArgumentException('Commercial provider migration cutover binding is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    private function assertCancellationBinding(
        object $subscription,
        int $expectedRevision,
        CommercialSubscriptionCancellationBinding $binding,
    ): array {
        $order = DB::table('commercial_orders')->where('id', $binding->order->value)->lockForUpdate()->first();
        if ($order === null
            || $this->stringValue($this->rowValue($order, 'state'), 'Commercial order state')
                !== CommercialOrderState::Pending->value
            || $this->integerValue($this->rowValue($order, 'revision')) !== $binding->expectedOrderRevision
            || $this->stringValue($this->rowValue($order, 'operation_reference'), 'Commercial order operation')
                !== 'subscription.cancellation'
            || $this->stringValue($this->rowValue($order, 'subject_reference'), 'Commercial order subject')
                !== $this->stringValue($this->rowValue($subscription, 'subject_reference'), 'Subscription subject')
            || $this->stringValue($this->rowValue($order, 'commercial_account_reference'), 'Commercial order account')
                !== $this->stringValue($this->rowValue($subscription, 'commercial_account_reference'), 'Subscription account')) {
            throw new InvalidArgumentException('Commercial subscription cancellation evidence is unavailable.');
        }

        $terms = $this->orderTerms($order);
        $effectiveAtValue = $this->rowValue($order, 'effective_at');
        $expiresAtValue = $this->rowValue($order, 'expires_at');
        if (! is_string($effectiveAtValue) || $effectiveAtValue === ''
            || ($expiresAtValue !== null && ! is_string($expiresAtValue))) {
            throw new InvalidArgumentException('Commercial subscription cancellation evidence is unavailable.');
        }
        try {
            $effectiveAt = new \DateTimeImmutable($effectiveAtValue);
            $expiresAt = is_string($expiresAtValue) ? new \DateTimeImmutable($expiresAtValue) : null;
            $orderDefinition = new CommercialOrderDefinition(
                $this->stringValue($this->rowValue($order, 'context_reference'), 'Commercial order context'),
                $this->stringValue($this->rowValue($order, 'commercial_account_reference'), 'Commercial order account'),
                $this->stringValue($this->rowValue($order, 'subject_reference'), 'Commercial order subject'),
                'subscription.cancellation',
                $terms,
                $effectiveAt,
                $expiresAt,
                $this->stringValue($this->rowValue($order, 'idempotency_key'), 'Commercial order idempotency key'),
            );
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Commercial subscription cancellation evidence is unavailable.',
                previous: $exception);
        }
        $storedOrderFingerprint = $this->stringValue(
            $this->rowValue($order, 'accepted_terms_fingerprint'), 'Commercial order terms fingerprint',
        );
        $orderId = $this->stringValue($this->rowValue($order, 'id'), 'Commercial order identity');
        $subscriptionId = $this->stringValue($this->rowValue($subscription, 'id'), 'Commercial subscription identity');
        $subscriptionTermsFingerprint = $this->stringValue(
            $this->rowValue($subscription, 'accepted_terms_fingerprint'), 'Commercial subscription terms fingerprint',
        );
        $acceptedTerms = $terms['accepted_terms'] ?? null;
        $effectiveUntilValue = $this->rowValue($subscription, 'effective_until');
        $termKeys = array_keys($terms);
        sort($termKeys);
        if (! hash_equals($storedOrderFingerprint, $orderDefinition->termsFingerprint)
            || ! hash_equals($binding->acceptedOrderTermsFingerprint, $orderDefinition->termsFingerprint)
            || $binding->order->value !== $orderId
            || ($terms['change_type'] ?? null) !== CommercialSubscriptionChangeType::Cancellation->value
            || ($terms['current_subscription_id'] ?? null) !== $subscriptionId
            || ($terms['source_revision'] ?? null) !== $expectedRevision
            || ($terms['source_terms'] ?? null) !== $subscriptionTermsFingerprint
            || ! is_array($acceptedTerms) || $acceptedTerms === []
            || $termKeys !== ['accepted_terms', 'change_type', 'current_subscription_id', 'source_revision', 'source_terms']
            || ! DB::table('commercial_accounts')->where('stable_reference', $this->rowValue($order,
                'commercial_account_reference'))->where('provider_context_reference', $this->rowValue($order,
                    'context_reference'))->exists()
            || ! is_string($effectiveUntilValue) || $effectiveAt < new \DateTimeImmutable($effectiveUntilValue)
            || CarbonImmutable::now()->lt($effectiveAt)
            || ($expiresAt !== null && CarbonImmutable::now()->gte($expiresAt))) {
            throw new InvalidArgumentException('Commercial subscription cancellation evidence is unavailable.');
        }

        return $binding->toArray();
    }

    /** @return array<string,mixed> */
    private function orderTerms(object $order): array
    {
        $encoded = $this->stringValue($this->rowValue($order, 'accepted_terms'), 'Commercial order accepted terms');
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial subscription cancellation evidence is unavailable.',
                previous: $exception);
        }
        if (! is_array($terms) || array_is_list($terms)) {
            throw new InvalidArgumentException('Commercial subscription cancellation evidence is unavailable.');
        }

        $result = [];
        foreach ($terms as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial subscription cancellation evidence is unavailable.');
            }
            $result[$key] = $value;
        }

        return $result;
    }

    /** @param array<string,mixed> $acceptedTerms */
    private function assertActivationBinding(
        object $row,
        array $acceptedTerms,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        CommercialSubscriptionActivationBinding $binding,
    ): void {
        $effectiveUntilValue = $this->rowValue($row, 'effective_until');
        $stored = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::from($this->stringValue(
                $this->rowValue($row, 'family'), 'Commercial subscription family',
            )),
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Commercial subscription subject'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account'),
            $this->stringValue($this->rowValue($row, 'product_reference'), 'Commercial subscription Product'),
            $this->integerValue($this->rowValue($row, 'product_version')),
            $acceptedTerms,
            new \DateTimeImmutable($this->stringValue($this->rowValue($row, 'effective_from'),
                'Commercial subscription effective start')),
            $effectiveUntilValue === null ? null : new \DateTimeImmutable($this->stringValue(
                $effectiveUntilValue, 'Commercial subscription effective end',
            )),
        );
        $accepted = $binding->acceptedSubscription;
        if ($binding->subscription->value !== $this->stringValue($this->rowValue($row, 'id'),
            'Commercial subscription identity')
            || $binding->expectedRevision !== $expectedRevision
            || $binding->actor->value !== $actor->value
            || $accepted->family !== $stored->family
            || $accepted->subjectReference !== $stored->subjectReference
            || $accepted->commercialAccountReference !== $stored->commercialAccountReference
            || $accepted->productReference !== $stored->productReference
            || $accepted->productVersion !== $stored->productVersion
            || ! hash_equals($stored->termsFingerprint(), $accepted->termsFingerprint())
            || $accepted->effectiveFrom != $stored->effectiveFrom
            || $accepted->effectiveUntil != $stored->effectiveUntil) {
            throw new InvalidArgumentException('Commercial subscription activation binding is unavailable.');
        }
    }

    /** Apply one accepted finite Trial extension without rewriting original accepted terms. */
    public function extendTrial(
        CanonicalIdentifier $subscription,
        int $expectedRevision,
        int $extensionSeconds,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($subscription, $expectedRevision, $extensionSeconds, $actor, $reason): int {
            $this->requireReason($reason);
            if ($extensionSeconds < 1) {
                throw new InvalidArgumentException('Trial extension duration is unavailable.');
            }
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->lockForUpdate()->first();
            if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision
                || $this->stringValue($this->rowValue($row, 'state'), 'Commercial subscription state')
                    !== CommercialSubscriptionState::Trial->value) {
                throw new InvalidArgumentException('Commercial trial is unavailable for extension.');
            }
            $acceptedTerms = $this->assertAcceptedTermsIntegrity($row);
            CommercialSubscriptionEntitlementPolicy::requireReferences($acceptedTerms, 'trial_entitlement_references');
            $policy = CommercialTrialExtensionPolicy::fromAcceptedTerms($acceptedTerms);
            $effectiveUntilValue = $this->rowValue($row, 'effective_until');
            if ($policy === null || $extensionSeconds > $policy->maximumSecondsPerExtension
                || ! is_string($effectiveUntilValue)) {
                throw new InvalidArgumentException('Accepted Trial extension policy is unavailable.');
            }
            $effectiveUntil = CarbonImmutable::parse($effectiveUntilValue);
            $now = CarbonImmutable::now();
            if (! $now->lt($effectiveUntil)) {
                throw new InvalidArgumentException('Expired Trial cannot be extended.');
            }
            $extensionCount = DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
                ->whereRaw("snapshot->>'event' = ?", ['trial_extension'])->count();
            if ($extensionCount >= $policy->maximumCount) {
                throw new InvalidArgumentException('Accepted Trial extension count is exhausted.');
            }
            $next = $expectedRevision + 1;
            $from = CommercialSubscriptionState::Trial;
            $before = $this->rowSnapshot($row, $from, $expectedRevision) + [
                'effective_until' => CommercialInstant::encode($effectiveUntil->toDateTimeImmutable()),
            ];
            try {
                $extendedUntil = $effectiveUntil->addSeconds($extensionSeconds);
            } catch (\Throwable $exception) {
                throw new InvalidArgumentException('Trial extension effective time is unavailable.', previous: $exception);
            }
            $grace = CommercialGracePolicy::fromAcceptedTerms($acceptedTerms, $effectiveUntil->toDateTimeImmutable());
            if ($grace !== null && $extendedUntil->gt(CarbonImmutable::instance($grace->effectiveFrom))) {
                throw new InvalidArgumentException('Trial extension conflicts with the accepted Grace window.');
            }
            $after = $this->rowSnapshot($row, $from, $next) + [
                'event' => 'trial_extension',
                'extension_seconds' => $extensionSeconds,
                'effective_until' => CommercialInstant::encode($extendedUntil->toDateTimeImmutable()),
            ];
            $this->authority->verify('commercial_subscriptions.extend_trial', $actor, $before, $after, $reason);
            DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
                'effective_until' => $extendedUntil,
                'revision' => $next,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'updated_at' => now(),
            ]);
            $this->history($subscription->value, $next, $from, $from, $actor, $reason, $after);

            return $next;
        }, 3);
    }

    /**
     * Execute one accepted base upgrade now; both source expiry and replacement activation are atomic.
     *
     * @param  list<CommercialCapacityVersionBinding>  $capacityBindings
     */
    public function replaceImmediately(
        CanonicalIdentifier $currentSubscription,
        int $expectedRevision,
        CommercialSubscriptionDefinition $acceptedReplacement,
        array $capacityBindings,
        CanonicalIdentifier $actor,
        string $reason,
        string $orderTermsFingerprint,
        string $activationConditionReference,
        string $activationEvidenceReference,
    ): CanonicalIdentifier {
        if ($expectedRevision < 1 || preg_match('/^[a-f0-9]{64}$/D', $orderTermsFingerprint) !== 1) {
            throw new InvalidArgumentException('Commercial subscription upgrade binding is unavailable.');
        }

        return DB::transaction(function () use (
            $currentSubscription, $expectedRevision, $acceptedReplacement, $capacityBindings, $actor, $reason,
            $orderTermsFingerprint, $activationConditionReference, $activationEvidenceReference,
        ): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $this->lockSubject($acceptedReplacement);
            CommercialEntitlementScopeLock::acquire(
                $acceptedReplacement->subjectReference,
                $acceptedReplacement->commercialAccountReference,
            );
            $current = DB::table('commercial_subscriptions')->where('id', $currentSubscription->value)
                ->lockForUpdate()->first();
            if ($current === null || $this->integerValue($this->rowValue($current, 'revision')) !== $expectedRevision) {
                throw new InvalidArgumentException('Commercial subscription upgrade source is unavailable.');
            }
            $this->assertAcceptedTermsIntegrity($current);
            if ($this->stringValue($this->rowValue($current, 'state'), 'Commercial subscription state')
                    !== CommercialSubscriptionState::Active->value
                || $this->stringValue($this->rowValue($current, 'family'), 'Commercial subscription family')
                    !== $acceptedReplacement->family->value
                || $this->stringValue($this->rowValue($current, 'subject_reference'), 'Commercial subscription subject')
                    !== $acceptedReplacement->subjectReference
                || $this->stringValue($this->rowValue($current, 'commercial_account_reference'), 'Commercial account')
                    !== $acceptedReplacement->commercialAccountReference) {
                throw new InvalidArgumentException('Commercial subscription upgrade source is unavailable.');
            }
            $now = CarbonImmutable::now();
            $sourceStart = $this->rowValue($current, 'effective_from');
            $sourceEnd = $this->rowValue($current, 'effective_until');
            if (! is_string($sourceStart) || $now->lt(CarbonImmutable::parse($sourceStart))
                || ($sourceEnd !== null && (! is_string($sourceEnd) || $now->gte(CarbonImmutable::parse($sourceEnd))))) {
                throw new InvalidArgumentException('Commercial subscription upgrade source term is unavailable.');
            }
            if (DB::table('commercial_subscriptions')->where('replaces_subscription_id', $currentSubscription->value)
                ->exists()) {
                throw new InvalidArgumentException('Commercial subscription replacement already exists.');
            }

            $replacement = new CommercialSubscriptionDefinition(
                $acceptedReplacement->family,
                $acceptedReplacement->subjectReference,
                $acceptedReplacement->commercialAccountReference,
                $acceptedReplacement->productReference,
                $acceptedReplacement->productVersion,
                $acceptedReplacement->acceptedTerms,
                $now->toDateTimeImmutable(),
                $acceptedReplacement->effectiveUntil,
            );
            $this->assertActivePublishedProduct($replacement, false);
            $this->assertRenewalAddonCompatibility($replacement, $currentSubscription->value);
            $id = CanonicalIdentifier::generate();
            $snapshot = $this->definitionSnapshot($id->value, $replacement,
                CommercialSubscriptionState::PendingActivation, 1, $currentSubscription->value);
            $snapshot['change_type'] = CommercialSubscriptionChangeType::Upgrade->value;
            $snapshot['source_revision'] = $expectedRevision;
            $snapshot['source_terms_fingerprint'] = $this->stringValue(
                $this->rowValue($current, 'accepted_terms_fingerprint'), 'Commercial subscription terms fingerprint',
            );
            $snapshot['order_terms_fingerprint'] = $orderTermsFingerprint;
            $this->authority->verify('commercial_subscriptions.transition', $actor,
                $this->rowSnapshot($current, CommercialSubscriptionState::Active, $expectedRevision), $snapshot, $reason);
            DB::table('commercial_subscriptions')->insert([
                'id' => $id->value,
                'family' => $replacement->family->value,
                'subject_reference' => $replacement->subjectReference,
                'commercial_account_reference' => $replacement->commercialAccountReference,
                'product_reference' => $replacement->productReference,
                'product_version' => $replacement->productVersion,
                'accepted_terms' => $replacement->canonicalTerms(),
                'accepted_terms_fingerprint' => $replacement->termsFingerprint(),
                'effective_from' => $replacement->effectiveFrom,
                'effective_until' => $replacement->effectiveUntil,
                'replaces_subscription_id' => $currentSubscription->value,
                'state' => CommercialSubscriptionState::PendingActivation->value,
                'revision' => 1,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            (new CommercialSubscriptionCapacityBindingStore)->persistForSubscription($id, $replacement, $capacityBindings);
            $this->history($id->value, 1, null, CommercialSubscriptionState::PendingActivation,
                $actor, $reason, $snapshot);

            $cutover = new CommercialSubscriptionReplacementCutoverBinding(
                $currentSubscription,
                $expectedRevision,
                $this->stringValue($this->rowValue($current, 'accepted_terms_fingerprint'),
                    'Commercial subscription terms fingerprint'),
                $orderTermsFingerprint,
                CommercialSubscriptionChangeType::Upgrade,
            );
            $activation = new CommercialSubscriptionActivationBinding(
                $id,
                1,
                $replacement,
                $actor,
                $activationConditionReference,
                $activationEvidenceReference,
                $cutover,
            );
            $this->transition($id, 1, CommercialSubscriptionState::Active, $actor, $reason,
                activationEvidence: $activation);

            return $id;
        }, 3);
    }

    public function scheduleRenewal(
        CommercialSubscriptionRenewalDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $replacement = $definition->replacement;
            $this->lockSubject($replacement);
            CommercialEntitlementScopeLock::acquire(
                $replacement->subjectReference,
                $replacement->commercialAccountReference,
            );
            $current = DB::table('commercial_subscriptions')->where('id', $definition->currentSubscription->value)
                ->lockForUpdate()->first();
            if ($current === null
                || $this->stringValue($this->rowValue($current, 'family'), 'Commercial subscription family')
                    !== $replacement->family->value
                || $this->stringValue($this->rowValue($current, 'subject_reference'), 'Commercial subscription subject')
                    !== $replacement->subjectReference
                || $this->stringValue($this->rowValue($current, 'commercial_account_reference'), 'Commercial account')
                    !== $replacement->commercialAccountReference) {
                throw new InvalidArgumentException('Commercial subscription is unavailable for renewal.');
            }
            $acceptedTerms = $this->assertAcceptedTermsIntegrity($current);
            $existingRenewal = DB::table('commercial_subscriptions')
                ->where('replaces_subscription_id', $definition->currentSubscription->value)
                ->lockForUpdate()->first();
            if ($existingRenewal !== null) {
                $this->assertAcceptedTermsIntegrity($existingRenewal);
                if (! $this->renewalMatches($existingRenewal, $replacement)) {
                    throw new InvalidArgumentException('Commercial subscription renewal idempotency key conflicts.');
                }
                if ($definition->capacityBindings !== null
                    && ! (new CommercialSubscriptionCapacityBindingStore)->matchesForSubscription(
                        CanonicalIdentifier::fromString($this->stringValue(
                            $this->rowValue($existingRenewal, 'id'), 'Commercial renewal identity',
                        )),
                        $replacement,
                        $definition->capacityBindings,
                    )) {
                    throw new InvalidArgumentException('Commercial subscription renewal Capacity binding conflicts.');
                }
                $renewal = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existingRenewal, 'id'),
                    'Commercial renewal identity'));
                $this->authority->verify('commercial_subscriptions.renew', $actor, [
                    'subscription_id' => $definition->currentSubscription->value,
                    'state' => $this->stringValue($this->rowValue($current, 'state'), 'Commercial subscription state'),
                ], $this->definitionSnapshot($renewal->value, $replacement,
                    CommercialSubscriptionState::from($this->stringValue($this->rowValue($existingRenewal, 'state'),
                        'Commercial renewal state')),
                    $this->integerValue($this->rowValue($existingRenewal, 'revision')),
                    $definition->currentSubscription->value), $reason);

                return $renewal;
            }
            if (! in_array($this->stringValue($this->rowValue($current, 'state'), 'Commercial subscription state'),
                [CommercialSubscriptionState::Trial->value, CommercialSubscriptionState::Active->value,
                    CommercialSubscriptionState::GracePeriod->value, CommercialSubscriptionState::Suspended->value], true)) {
                throw new InvalidArgumentException('Commercial subscription is unavailable for renewal.');
            }
            $currentState = CommercialSubscriptionState::from(
                $this->stringValue($this->rowValue($current, 'state'), 'Commercial subscription state'),
            );
            $currentUntil = $this->rowValue($current, 'effective_until');
            if (! is_string($currentUntil)) {
                throw new InvalidArgumentException('Commercial subscription renewal would overlap the current term.');
            }
            $minimumStart = CarbonImmutable::parse($currentUntil)->toDateTimeImmutable();
            $fromGrace = $currentState === CommercialSubscriptionState::GracePeriod;
            if ($currentState === CommercialSubscriptionState::Suspended) {
                $fromGrace = DB::table('commercial_subscription_history')
                    ->where('subscription_id', $definition->currentSubscription->value)
                    ->where('revision', $this->integerValue($this->rowValue($current, 'revision')))
                    ->where('from_state', CommercialSubscriptionState::GracePeriod->value)
                    ->where('to_state', CommercialSubscriptionState::Suspended->value)->exists();
            }
            if ($fromGrace) {
                $grace = CommercialGracePolicy::fromAcceptedTerms($acceptedTerms, $minimumStart);
                if ($grace === null) {
                    throw new InvalidArgumentException('Accepted Grace terms are unavailable for renewal.');
                }
                if ($grace->effectiveUntil > $minimumStart) {
                    $minimumStart = $grace->effectiveUntil;
                }
            }
            if ($replacement->effectiveFrom < $minimumStart) {
                throw new InvalidArgumentException('Commercial subscription renewal would overlap the current term.');
            }
            $this->assertActivePublishedProduct($replacement, false);
            $this->assertRenewalAddonCompatibility($replacement, $definition->currentSubscription->value);
            $id = CanonicalIdentifier::generate();
            $snapshot = $this->definitionSnapshot($id->value, $replacement,
                CommercialSubscriptionState::PendingActivation, 1, $definition->currentSubscription->value);
            $this->authority->verify('commercial_subscriptions.renew', $actor, [
                'subscription_id' => $definition->currentSubscription->value,
                'state' => $this->stringValue($this->rowValue($current, 'state'), 'Commercial subscription state'),
            ], $snapshot, $reason);
            DB::table('commercial_subscriptions')->insert([
                'id' => $id->value, 'family' => $replacement->family->value,
                'subject_reference' => $replacement->subjectReference,
                'commercial_account_reference' => $replacement->commercialAccountReference,
                'product_reference' => $replacement->productReference, 'product_version' => $replacement->productVersion,
                'accepted_terms' => $replacement->canonicalTerms(),
                'accepted_terms_fingerprint' => $replacement->termsFingerprint(),
                'effective_from' => $replacement->effectiveFrom, 'effective_until' => $replacement->effectiveUntil,
                'replaces_subscription_id' => $definition->currentSubscription->value,
                'state' => CommercialSubscriptionState::PendingActivation->value, 'revision' => 1,
                'actor_reference' => $actor->value, 'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
            ]);
            (new CommercialSubscriptionCapacityBindingStore)->persistForSubscription(
                $id, $replacement, $definition->capacityBindings,
            );
            $this->history($id->value, 1, null, CommercialSubscriptionState::PendingActivation, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    /** Schedule accepted target-account terms after a finite source term; structural cutover remains separately governed. */
    public function scheduleProviderMigration(
        CommercialSubscriptionProviderMigrationDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $replacement = $definition->replacement;
            $this->lockSubject($replacement);
            $sourceAccount = DB::table('commercial_subscriptions')
                ->where('id', $definition->sourceSubscription->value)->value('commercial_account_reference');
            if (! is_string($sourceAccount) || $sourceAccount === '') {
                throw new InvalidArgumentException('Commercial provider migration source is unavailable.');
            }
            if ($sourceAccount === $replacement->commercialAccountReference) {
                throw new InvalidArgumentException('Commercial provider migration requires a distinct target account.');
            }
            $accounts = [$replacement->commercialAccountReference, $sourceAccount];
            sort($accounts, SORT_STRING);
            foreach ($accounts as $account) {
                CommercialEntitlementScopeLock::acquire($replacement->subjectReference, $account);
            }
            $current = DB::table('commercial_subscriptions')->where('id', $definition->sourceSubscription->value)
                ->lockForUpdate()->first();
            if ($current === null
                || $this->integerValue($this->rowValue($current, 'revision')) !== $definition->expectedRevision
                || $this->stringValue($this->rowValue($current, 'family'), 'Commercial subscription family')
                    !== $replacement->family->value
                || $this->stringValue($this->rowValue($current, 'subject_reference'), 'Commercial subscription subject')
                    !== $replacement->subjectReference) {
                throw new InvalidArgumentException('Commercial provider migration source is unavailable.');
            }
            if ($this->stringValue($this->rowValue($current, 'commercial_account_reference'), 'Commercial account')
                !== $sourceAccount) {
                throw new InvalidArgumentException('Commercial provider migration source account changed.');
            }
            $acceptedTerms = $this->assertAcceptedTermsIntegrity($current);
            $sourceState = CommercialSubscriptionState::from($this->stringValue(
                $this->rowValue($current, 'state'), 'Commercial subscription state',
            ));
            if (! in_array($sourceState, [CommercialSubscriptionState::Active, CommercialSubscriptionState::GracePeriod,
                CommercialSubscriptionState::Suspended], true)) {
                throw new InvalidArgumentException('Commercial provider migration source is not eligible.');
            }
            $sourceEnd = $this->rowValue($current, 'effective_until');
            if (! is_string($sourceEnd)) {
                throw new InvalidArgumentException('Commercial provider migration requires a finite source term.');
            }
            $minimumStart = CarbonImmutable::parse($sourceEnd);
            $fromGrace = $sourceState === CommercialSubscriptionState::GracePeriod;
            if ($sourceState === CommercialSubscriptionState::Suspended) {
                $fromGrace = DB::table('commercial_subscription_history')
                    ->where('subscription_id', $definition->sourceSubscription->value)
                    ->where('revision', $definition->expectedRevision)
                    ->where('from_state', CommercialSubscriptionState::GracePeriod->value)
                    ->where('to_state', CommercialSubscriptionState::Suspended->value)->exists();
            }
            if ($fromGrace) {
                $grace = CommercialGracePolicy::fromAcceptedTerms($acceptedTerms, $minimumStart);
                if ($grace === null) {
                    throw new InvalidArgumentException('Accepted Grace terms are unavailable for provider migration.');
                }
                if ($grace->effectiveUntil > $minimumStart) {
                    $minimumStart = $grace->effectiveUntil;
                }
            }
            if ($replacement->effectiveFrom < $minimumStart->toDateTimeImmutable()) {
                throw new InvalidArgumentException('Commercial provider migration would overlap accepted source terms.');
            }
            $this->assertCommercialAccount($replacement->commercialAccountReference);
            $targetContext = DB::table('commercial_accounts')->where('stable_reference',
                $replacement->commercialAccountReference)->value('provider_context_reference');
            if ($targetContext !== $definition->selection->price->commercialContextReference
                || $replacement->acceptedTerms !== $definition->selection->snapshot()) {
                throw new InvalidArgumentException('Commercial provider migration target account and offer do not match.');
            }
            $this->assertActivePublishedProduct($replacement);
            $currentOffer = (new CommercialOfferResolver)->resolve(
                $definition->selection->agreement->definition->providerReference,
                $definition->selection->price->productReference,
                $definition->selection->price->productVersion,
                $definition->selection->price->commercialContextReference,
                $definition->selection->price->eligibilityReference,
                $definition->selection->termReference,
                $replacement->effectiveFrom,
            );
            if ($currentOffer->snapshot() !== $definition->selection->snapshot()) {
                throw new InvalidArgumentException('Accepted provider migration terms have changed.');
            }
            $openAddons = DB::table('commercial_purchased_addons')
                ->where('base_subscription_id', $definition->sourceSubscription->value)
                ->whereIn('state', [CommercialAddonState::PendingActivation->value, CommercialAddonState::Active->value,
                    CommercialAddonState::Suspended->value])->exists();
            if ($openAddons) {
                throw new InvalidArgumentException('Commercial provider migration requires explicit Add-on continuity handling.');
            }
            $acceptance = new CommercialSubscriptionProviderMigrationAcceptanceBinding(
                $definition->sourceSubscription,
                $definition->expectedRevision,
                $sourceAccount,
                $this->stringValue($this->rowValue($current, 'accepted_terms_fingerprint'),
                    'Commercial subscription terms fingerprint'),
                $replacement,
                $definition->selection,
                $actor,
                $definition->acceptanceReference,
            );
            $this->providerMigrationVerifier->verify($acceptance);
            $this->authority->verify('commercial_subscriptions.provider_migrate', $actor, [
                'source_subscription_id' => $definition->sourceSubscription->value,
                'source_revision' => $definition->expectedRevision,
                'source_terms_fingerprint' => $acceptance->sourceTermsFingerprint,
            ], $acceptance->toArray(), $reason);

            $existing = DB::table('commercial_subscriptions')->where('replaces_subscription_id',
                $definition->sourceSubscription->value)->lockForUpdate()->first();
            if ($existing !== null) {
                $existingId = $this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial migration subscription identity');
                $history = DB::table('commercial_subscription_history')->where('subscription_id', $existingId)
                    ->where('revision', 1)->where('to_state', CommercialSubscriptionState::PendingActivation->value)
                    ->first();
                $historySnapshot = $history === null ? [] : $this->decodeTerms($this->stringValue(
                    $this->rowValue($history, 'snapshot'), 'Commercial migration history',
                ));
                $existingAcceptance = $historySnapshot['provider_migration_acceptance'] ?? null;
                if (! $this->renewalMatches($existing, $replacement) || ! is_array($existingAcceptance)
                    || ($existingAcceptance['source_revision'] ?? null) !== $definition->expectedRevision
                    || ($existingAcceptance['source_terms_fingerprint'] ?? null) !== $acceptance->sourceTermsFingerprint
                    || ($existingAcceptance['acceptance_reference'] ?? null) !== $definition->acceptanceReference) {
                    throw new InvalidArgumentException('Commercial provider migration idempotency key conflicts.');
                }

                return CanonicalIdentifier::fromString($existingId);
            }

            $id = CanonicalIdentifier::generate();
            $snapshot = $this->definitionSnapshot($id->value, $replacement,
                CommercialSubscriptionState::PendingActivation, 1, $definition->sourceSubscription->value);
            $snapshot['provider_migration_acceptance'] = $acceptance->toArray();
            DB::table('commercial_subscriptions')->insert([
                'id' => $id->value, 'family' => $replacement->family->value,
                'subject_reference' => $replacement->subjectReference,
                'commercial_account_reference' => $replacement->commercialAccountReference,
                'product_reference' => $replacement->productReference, 'product_version' => $replacement->productVersion,
                'accepted_terms' => $replacement->canonicalTerms(),
                'accepted_terms_fingerprint' => $replacement->termsFingerprint(),
                'effective_from' => $replacement->effectiveFrom, 'effective_until' => $replacement->effectiveUntil,
                'replaces_subscription_id' => $definition->sourceSubscription->value,
                'state' => CommercialSubscriptionState::PendingActivation->value, 'revision' => 1,
                'actor_reference' => $actor->value, 'reason' => $reason, 'created_at' => now(), 'updated_at' => now(),
            ]);
            (new CommercialSubscriptionCapacityBindingStore)->persistForSubscription(
                $id, $replacement, $definition->capacityBindings,
            );
            $this->history($id->value, 1, null, CommercialSubscriptionState::PendingActivation,
                $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    /** Schedule separately accepted paid terms after a still-effective Trial. */
    public function scheduleTrialConversion(
        CommercialTrialConversionDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $replacement = $definition->replacement;
            $this->lockSubject($replacement);
            $current = DB::table('commercial_subscriptions')->where('id', $definition->currentTrial->value)
                ->lockForUpdate()->first();
            if ($current === null
                || $this->integerValue($this->rowValue($current, 'revision')) !== $definition->expectedRevision
                || $this->stringValue($this->rowValue($current, 'state'), 'Commercial subscription state')
                    !== CommercialSubscriptionState::Trial->value
                || $this->stringValue($this->rowValue($current, 'family'), 'Commercial subscription family')
                    !== $replacement->family->value
                || $this->stringValue($this->rowValue($current, 'subject_reference'), 'Commercial subscription subject')
                    !== $replacement->subjectReference
                || $this->stringValue($this->rowValue($current, 'commercial_account_reference'), 'Commercial account')
                    !== $replacement->commercialAccountReference) {
                throw new InvalidArgumentException('Commercial Trial is unavailable for conversion.');
            }
            $this->assertAcceptedTermsIntegrity($current);
            $effectiveFrom = $this->rowValue($current, 'effective_from');
            $effectiveUntil = $this->rowValue($current, 'effective_until');
            if (! is_string($effectiveFrom) || ! is_string($effectiveUntil)) {
                throw new InvalidArgumentException('Commercial Trial term is unavailable for conversion.');
            }
            $trialStartsAt = CarbonImmutable::parse($effectiveFrom);
            $trialEndsAt = CarbonImmutable::parse($effectiveUntil);
            $now = CarbonImmutable::now();
            if ($now->lt($trialStartsAt) || ! $now->lt($trialEndsAt)
                || $replacement->effectiveFrom < $trialEndsAt->toDateTimeImmutable()) {
                throw new InvalidArgumentException('Commercial Trial conversion would overlap or use an ineligible Trial.');
            }
            $this->assertActivePublishedProduct($replacement);
            $selection = $definition->selection;
            $currentOffer = (new CommercialOfferResolver)->resolve(
                $selection->agreement->definition->providerReference,
                $selection->price->productReference,
                $selection->price->productVersion,
                $selection->price->commercialContextReference,
                $selection->price->eligibilityReference,
                $selection->termReference,
                $replacement->effectiveFrom,
            );
            if ($currentOffer->snapshot() !== $selection->snapshot()) {
                throw new InvalidArgumentException('Accepted Trial conversion terms have changed.');
            }
            $this->trialConversionVerifier->verify(new CommercialTrialConversionAcceptanceBinding(
                $definition->currentTrial,
                $definition->expectedRevision,
                $this->stringValue($this->rowValue($current, 'accepted_terms_fingerprint'),
                    'Commercial Trial terms fingerprint'),
                $replacement,
                $selection,
                $actor,
                $definition->acceptanceReference,
            ));

            $paidSubscription = $this->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
                $definition->currentTrial,
                $replacement,
            ), $actor, $reason);
            $this->authority->verify('commercial_subscriptions.convert_trial', $actor, [
                'trial_subscription_id' => $definition->currentTrial->value,
                'trial_revision' => $definition->expectedRevision,
                'trial_terms_fingerprint' => $this->stringValue($this->rowValue($current, 'accepted_terms_fingerprint'),
                    'Commercial Trial terms fingerprint'),
            ], [
                'replacement_subscription_id' => $paidSubscription->value,
                'replacement_state' => CommercialSubscriptionState::PendingActivation->value,
                'replacement_terms_fingerprint' => $replacement->termsFingerprint(),
                'replacement_offer' => $selection->snapshot(),
                'acceptance_reference' => $definition->acceptanceReference,
            ], $reason);

            return $paidSubscription;
        }, 3);
    }

    /** Convert a live Trial at the accepted server-time boundary into separately accepted paid terms. */
    public function convertTrialImmediately(
        CommercialTrialConversionDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
        string $capacityEvidenceReference,
        string $activationConditionReference,
        string $activationEvidenceReference,
    ): CanonicalIdentifier {
        return DB::transaction(function () use (
            $definition,
            $actor,
            $reason,
            $capacityEvidenceReference,
            $activationConditionReference,
            $activationEvidenceReference,
        ): CanonicalIdentifier {
            $this->requireReason($reason);
            SecurityChangeFence::acquire();
            $replacement = $definition->replacement;
            $this->lockSubject($replacement);
            CommercialEntitlementScopeLock::acquire(
                $replacement->subjectReference,
                $replacement->commercialAccountReference,
            );
            $current = DB::table('commercial_subscriptions')->where('id', $definition->currentTrial->value)
                ->lockForUpdate()->first();
            if ($current === null
                || $this->stringValue($this->rowValue($current, 'family'), 'Commercial subscription family')
                    !== $replacement->family->value
                || $this->stringValue($this->rowValue($current, 'subject_reference'), 'Commercial subscription subject')
                    !== $replacement->subjectReference
                || $this->stringValue($this->rowValue($current, 'commercial_account_reference'), 'Commercial account')
                    !== $replacement->commercialAccountReference) {
                throw new InvalidArgumentException('Commercial Trial is unavailable for immediate conversion.');
            }
            $this->assertAcceptedTermsIntegrity($current);
            $fingerprint = $this->stringValue($this->rowValue($current, 'accepted_terms_fingerprint'),
                'Commercial Trial terms fingerprint');
            $selection = $definition->selection;
            $currentOffer = (new CommercialOfferResolver)->resolve(
                $selection->agreement->definition->providerReference,
                $selection->price->productReference,
                $selection->price->productVersion,
                $selection->price->commercialContextReference,
                $selection->price->eligibilityReference,
                $selection->termReference,
                $replacement->effectiveFrom,
            );
            if ($currentOffer->snapshot() !== $selection->snapshot()) {
                throw new InvalidArgumentException('Accepted Trial conversion terms have changed.');
            }
            $this->trialConversionVerifier->verify(new CommercialTrialConversionAcceptanceBinding(
                $definition->currentTrial,
                $definition->expectedRevision,
                $fingerprint,
                $replacement,
                $selection,
                $actor,
                $definition->acceptanceReference,
            ));

            $existing = DB::table('commercial_subscriptions')
                ->where('replaces_subscription_id', $definition->currentTrial->value)
                ->lockForUpdate()->first();
            if ($existing !== null) {
                $this->assertAcceptedTermsIntegrity($existing);
                $child = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial conversion subscription identity'));
                $trialRevision = $this->integerValue($this->rowValue($current, 'revision'));
                if ($trialRevision !== $definition->expectedRevision + 1
                    || $this->stringValue($this->rowValue($current, 'state'), 'Commercial Trial state')
                        !== CommercialSubscriptionState::Expired->value
                    || ! $this->renewalMatches($existing, $replacement)
                    || ! $this->hasImmediateConversionHistory($current, $existing, $definition, $actor,
                        $capacityEvidenceReference, $activationConditionReference, $activationEvidenceReference)) {
                    throw new InvalidArgumentException('Commercial Trial conversion idempotency key conflicts.');
                }
                $state = CommercialSubscriptionState::from($this->stringValue(
                    $this->rowValue($existing, 'state'), 'Commercial conversion subscription state',
                ));
                $this->authority->verify('commercial_subscriptions.convert_trial', $actor, [
                    'trial_subscription_id' => $definition->currentTrial->value,
                    'trial_revision' => $definition->expectedRevision,
                    'trial_terms_fingerprint' => $fingerprint,
                ], [
                    'replacement_subscription_id' => $child->value,
                    'replacement_state' => $state->value,
                    'replacement_terms_fingerprint' => $replacement->termsFingerprint(),
                    'replacement_offer' => $selection->snapshot(),
                    'acceptance_reference' => $definition->acceptanceReference,
                    'capacity_evidence_reference' => $capacityEvidenceReference,
                ], $reason);

                return $child;
            }

            if ($this->integerValue($this->rowValue($current, 'revision')) !== $definition->expectedRevision
                || $this->stringValue($this->rowValue($current, 'state'), 'Commercial Trial state')
                    !== CommercialSubscriptionState::Trial->value) {
                throw new InvalidArgumentException('Commercial Trial is unavailable for immediate conversion.');
            }
            $effectiveFromValue = $this->rowValue($current, 'effective_from');
            $effectiveUntilValue = $this->rowValue($current, 'effective_until');
            if (! is_string($effectiveFromValue) || ! is_string($effectiveUntilValue)) {
                throw new InvalidArgumentException('Commercial Trial term is unavailable for immediate conversion.');
            }
            $trialStartsAt = CarbonImmutable::parse($effectiveFromValue);
            $trialEndsAt = CarbonImmutable::parse($effectiveUntilValue);
            $now = CarbonImmutable::now();
            if ($now->lt($trialStartsAt) || ! $now->lt($trialEndsAt)
                || $replacement->effectiveFrom->format('U') !== $now->format('U')
                || $replacement->effectiveFrom < $trialStartsAt
                || $replacement->effectiveFrom >= $trialEndsAt) {
                throw new InvalidArgumentException('Commercial Trial conversion must begin at the current effective time.');
            }

            $this->assertActivePublishedProduct($replacement);
            $this->assertRenewalAddonCompatibility($replacement, $definition->currentTrial->value);
            $capacityBinding = new CommercialTrialConversionCapacityBinding(
                $definition->currentTrial,
                $definition->expectedRevision,
                $fingerprint,
                $replacement,
                $selection,
                $actor,
                $definition->acceptanceReference,
                $capacityEvidenceReference,
            );
            $this->trialConversionCapacityVerifier->verify($capacityBinding);
            $paidSubscription = CanonicalIdentifier::generate();
            $after = [
                'replacement_subscription_id' => $paidSubscription->value,
                'replacement_state' => CommercialSubscriptionState::Active->value,
                'replacement_terms_fingerprint' => $replacement->termsFingerprint(),
                'replacement_offer' => $selection->snapshot(),
                'acceptance_reference' => $definition->acceptanceReference,
                'activation_condition_reference' => $activationConditionReference,
                'activation_evidence_reference' => $activationEvidenceReference,
                'capacity_evidence_reference' => $capacityEvidenceReference,
                'effective_from' => CommercialInstant::encode($replacement->effectiveFrom),
            ];
            $before = [
                'trial_subscription_id' => $definition->currentTrial->value,
                'trial_revision' => $definition->expectedRevision,
                'trial_terms_fingerprint' => $fingerprint,
            ];
            $this->authority->verify('commercial_subscriptions.convert_trial', $actor, $before, $after, $reason);

            $nextTrialRevision = $definition->expectedRevision + 1;
            $trialAfter = $this->rowSnapshot($current, CommercialSubscriptionState::Expired, $nextTrialRevision) + [
                'event' => 'immediate_paid_conversion',
                'previous_effective_until' => CommercialInstant::encode($trialEndsAt->toDateTimeImmutable()),
                'effective_until' => CommercialInstant::encode($replacement->effectiveFrom),
                'paid_subscription_id' => $paidSubscription->value,
                'acceptance_reference' => $definition->acceptanceReference,
                'capacity_evidence_reference' => $capacityEvidenceReference,
                'replacement_terms_fingerprint' => $replacement->termsFingerprint(),
            ];
            DB::table('commercial_subscriptions')->where('id', $definition->currentTrial->value)->update([
                'effective_until' => $replacement->effectiveFrom,
                'state' => CommercialSubscriptionState::Expired->value,
                'revision' => $nextTrialRevision,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'updated_at' => now(),
            ]);
            $this->history($definition->currentTrial->value, $nextTrialRevision, CommercialSubscriptionState::Trial,
                CommercialSubscriptionState::Expired, $actor, $reason, $trialAfter);

            $pending = $this->definitionSnapshot($paidSubscription->value, $replacement,
                CommercialSubscriptionState::PendingActivation, 1, $definition->currentTrial->value) + [
                    'event' => 'immediate_paid_conversion',
                    'acceptance_reference' => $definition->acceptanceReference,
                    'capacity_evidence_reference' => $capacityEvidenceReference,
                ];
            DB::table('commercial_subscriptions')->insert([
                'id' => $paidSubscription->value,
                'family' => $replacement->family->value,
                'subject_reference' => $replacement->subjectReference,
                'commercial_account_reference' => $replacement->commercialAccountReference,
                'product_reference' => $replacement->productReference,
                'product_version' => $replacement->productVersion,
                'accepted_terms' => $replacement->canonicalTerms(),
                'accepted_terms_fingerprint' => $replacement->termsFingerprint(),
                'effective_from' => $replacement->effectiveFrom,
                'effective_until' => $replacement->effectiveUntil,
                'replaces_subscription_id' => $definition->currentTrial->value,
                'state' => CommercialSubscriptionState::PendingActivation->value,
                'revision' => 1,
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            (new CommercialSubscriptionCapacityBindingStore)->persistForSubscription($paidSubscription, $replacement);
            $this->history($paidSubscription->value, 1, null, CommercialSubscriptionState::PendingActivation,
                $actor, $reason, $pending);
            $activation = new CommercialSubscriptionActivationBinding(
                $paidSubscription,
                1,
                $replacement,
                $actor,
                $activationConditionReference,
                $activationEvidenceReference,
            );
            $this->transition($paidSubscription, 1, CommercialSubscriptionState::Active, $actor, $reason, $activation);

            return $paidSubscription;
        }, 3);
    }

    /** @return array<string,mixed> */
    public function snapshot(CanonicalIdentifier $subscription): array
    {
        $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial subscription is unavailable.');
        }
        $this->assertAcceptedTermsIntegrity($row);

        return $this->rowSnapshot($row, CommercialSubscriptionState::from(
            $this->stringValue($this->rowValue($row, 'state'), 'Commercial subscription state'),
        ), $this->integerValue($this->rowValue($row, 'revision')));
    }

    private function lockSubject(CommercialSubscriptionDefinition $definition): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            'commercial-subscription:'.$definition->family->value.':'.$definition->subjectReference,
        ]);
    }

    private function renewalMatches(object $row, CommercialSubscriptionDefinition $replacement): bool
    {
        $effectiveUntil = $this->rowValue($row, 'effective_until');

        return $this->stringValue($this->rowValue($row, 'family'), 'Commercial renewal family')
                === $replacement->family->value
            && $this->stringValue($this->rowValue($row, 'subject_reference'), 'Commercial renewal subject')
                === $replacement->subjectReference
            && $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial renewal account')
                === $replacement->commercialAccountReference
            && $this->stringValue($this->rowValue($row, 'product_reference'), 'Commercial renewal product')
                === $replacement->productReference
            && $this->integerValue($this->rowValue($row, 'product_version')) === $replacement->productVersion
            && $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'), 'Commercial renewal terms')
                === $replacement->termsFingerprint()
            && $this->sameInstant($this->rowValue($row, 'effective_from'), $replacement->effectiveFrom)
            && $this->sameInstant($effectiveUntil, $replacement->effectiveUntil);
    }

    private function hasImmediateConversionHistory(
        object $trial,
        object $paidSubscription,
        CommercialTrialConversionDefinition $definition,
        CanonicalIdentifier $actor,
        string $capacityEvidenceReference,
        string $activationConditionReference,
        string $activationEvidenceReference,
    ): bool {
        $trialId = $this->stringValue($this->rowValue($trial, 'id'), 'Commercial Trial identity');
        $paidId = $this->stringValue($this->rowValue($paidSubscription, 'id'),
            'Commercial conversion subscription identity');
        $trialHistory = DB::table('commercial_subscription_history')
            ->where('subscription_id', $trialId)
            ->where('revision', $definition->expectedRevision + 1)
            ->where('from_state', CommercialSubscriptionState::Trial->value)
            ->where('to_state', CommercialSubscriptionState::Expired->value)
            ->first();
        $pendingHistory = DB::table('commercial_subscription_history')
            ->where('subscription_id', $paidId)->where('revision', 1)
            ->where('to_state', CommercialSubscriptionState::PendingActivation->value)->first();
        $activeHistory = DB::table('commercial_subscription_history')
            ->where('subscription_id', $paidId)
            ->where('to_state', CommercialSubscriptionState::Active->value)
            ->whereRaw("snapshot->'activation_evidence' IS NOT NULL")
            ->orderByDesc('revision')->first();
        if ($trialHistory === null || $pendingHistory === null || $activeHistory === null
            || $this->stringValue($this->rowValue($trialHistory, 'actor_reference'), 'Conversion actor') !== $actor->value) {
            return false;
        }
        $trialSnapshot = $this->decodeTerms($this->stringValue($this->rowValue($trialHistory, 'snapshot'),
            'Commercial Trial conversion history'));
        $pendingSnapshot = $this->decodeTerms($this->stringValue($this->rowValue($pendingHistory, 'snapshot'),
            'Commercial paid conversion history'));
        $activeSnapshot = $this->decodeTerms($this->stringValue($this->rowValue($activeHistory, 'snapshot'),
            'Commercial paid activation history'));
        $activation = $activeSnapshot['activation_evidence'] ?? null;

        return ($trialSnapshot['event'] ?? null) === 'immediate_paid_conversion'
            && ($trialSnapshot['paid_subscription_id'] ?? null) === $paidId
            && ($trialSnapshot['acceptance_reference'] ?? null) === $definition->acceptanceReference
            && ($trialSnapshot['capacity_evidence_reference'] ?? null) === $capacityEvidenceReference
            && ($pendingSnapshot['event'] ?? null) === 'immediate_paid_conversion'
            && ($pendingSnapshot['acceptance_reference'] ?? null) === $definition->acceptanceReference
            && ($pendingSnapshot['capacity_evidence_reference'] ?? null) === $capacityEvidenceReference
            && is_array($activation)
            && ($activation['actor_reference'] ?? null) === $actor->value
            && ($activation['activation_condition_reference'] ?? null) === $activationConditionReference
            && ($activation['evidence_reference'] ?? null) === $activationEvidenceReference;
    }

    private function sameInstant(mixed $stored, ?\DateTimeImmutable $expected): bool
    {
        if ($stored === null || $expected === null) {
            return $stored === null && $expected === null;
        }
        if (! is_string($stored)) {
            return false;
        }
        try {
            return (new \DateTimeImmutable($stored))->format('U.u') === $expected->format('U.u');
        } catch (\Throwable) {
            return false;
        }
    }

    private function assertActivePublishedProduct(
        CommercialSubscriptionDefinition $definition,
        bool $requireActiveSale = true,
    ): void {
        $query = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $definition->productReference)
            ->where('versions.version', $definition->productVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->whereRaw("versions.definition->>'family' = ?", [$definition->family->value]);
        if ($requireActiveSale) {
            $query->where('catalogues.state', CommercialCatalogueRecordState::Active->value);
        }
        $eligible = $query->exists();
        if (! $eligible) {
            throw new InvalidArgumentException('Commercial subscription product is not eligible.');
        }
    }

    private function assertRenewalAddonCompatibility(
        CommercialSubscriptionDefinition $replacement,
        string $currentSubscriptionId,
    ): void {
        $encodedProduct = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $replacement->productReference)
            ->where('versions.version', $replacement->productVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->value('versions.definition');
        if (! is_string($encodedProduct)) {
            throw new InvalidArgumentException('Commercial subscription renewal Product is unavailable.');
        }
        try {
            $decodedProduct = json_decode($encodedProduct, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($decodedProduct) || array_is_list($decodedProduct)) {
                throw new InvalidArgumentException('Commercial subscription renewal Product is unavailable.');
            }
            $product = CommercialProductDefinition::fromArray($decodedProduct);
        } catch (JsonException|InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Commercial subscription renewal Product is unavailable.',
                previous: $exception);
        }
        if ($product->family !== $replacement->family) {
            throw new InvalidArgumentException('Commercial subscription renewal Product is unavailable.');
        }

        $addons = DB::table('commercial_purchased_addons')
            ->where('base_subscription_id', $currentSubscriptionId)
            ->whereIn('state', [CommercialAddonState::PendingActivation->value, CommercialAddonState::Active->value,
                CommercialAddonState::Suspended->value])
            ->lockForUpdate()->get();
        foreach ($addons as $row) {
            if ($this->stringValue($this->rowValue($row, 'subject_reference'), 'Purchased add-on subject')
                    !== $replacement->subjectReference
                || $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account')
                    !== $replacement->commercialAccountReference) {
                throw new InvalidArgumentException('Purchased add-on base subscription binding is unavailable.');
            }
            $effectiveFrom = new \DateTimeImmutable($this->stringValue(
                $this->rowValue($row, 'effective_from'), 'Purchased add-on effective start',
            ));
            $effectiveUntilValue = $this->rowValue($row, 'effective_until');
            $effectiveUntil = $effectiveUntilValue === null ? null : new \DateTimeImmutable(
                $this->stringValue($effectiveUntilValue, 'Purchased add-on effective end'),
            );
            if (($replacement->effectiveUntil !== null && $effectiveFrom >= $replacement->effectiveUntil)
                || ($effectiveUntil !== null && $effectiveUntil <= $replacement->effectiveFrom)) {
                continue;
            }

            $terms = $this->decodeTerms($this->stringValue(
                $this->rowValue($row, 'accepted_terms'), 'Purchased add-on accepted terms',
            ));
            $addon = new CommercialPurchasedAddonDefinition(
                CommercialAddonType::from($this->stringValue($this->rowValue($row, 'addon_type'),
                    'Purchased add-on type')),
                $this->stringValue($this->rowValue($row, 'subject_reference'), 'Purchased add-on subject'),
                $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account'),
                $this->stringValue($this->rowValue($row, 'addon_reference'), 'Purchased add-on reference'),
                $this->integerValue($this->rowValue($row, 'addon_version')),
                $this->stringValue($this->rowValue($row, 'idempotency_key'), 'Purchased add-on idempotency key'),
                CanonicalIdentifier::fromString($this->stringValue($this->rowValue($row, 'base_subscription_id'),
                    'Purchased add-on base subscription')),
                null,
                $terms,
                $effectiveFrom,
                $effectiveUntil,
            );
            $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
                'Purchased add-on accepted terms fingerprint');
            if (! hash_equals($fingerprint, $addon->termsFingerprint())) {
                throw new InvalidArgumentException('Purchased add-on accepted terms integrity check failed.');
            }

            $encodedAddon = DB::table('commercial_catalogue_versions as versions')
                ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::AddonType->value)
                ->where('catalogues.stable_reference', $addon->addonReference)
                ->where('versions.version', $addon->addonVersion)
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->value('versions.definition');
            if (! is_string($encodedAddon)) {
                throw new InvalidArgumentException('Purchased add-on catalogue definition is unavailable.');
            }
            try {
                $decodedAddon = json_decode($encodedAddon, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($decodedAddon) || array_is_list($decodedAddon)) {
                    throw new InvalidArgumentException('Purchased add-on catalogue definition is unavailable.');
                }
                $addonDefinition = CommercialAddonDefinition::fromArray($decodedAddon);
            } catch (JsonException|InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Purchased add-on catalogue definition is unavailable.',
                    previous: $exception);
            }

            $compatible = $addonDefinition->type === $addon->type
                && in_array($addon->type->value, $product->allowedAddonTypes, true)
                && $addonDefinition->appliesTo($replacement->family, $replacement->productReference,
                    $replacement->productVersion);
            if ($compatible && $this->duplicatesProductBooleanEntitlement($addonDefinition, $product)) {
                $compatible = false;
            }
            if (! $compatible) {
                throw new InvalidArgumentException(
                    'Existing purchased add-on requires explicit resolution before base subscription renewal.',
                );
            }
        }
    }

    private function duplicatesProductBooleanEntitlement(
        CommercialAddonDefinition $addon,
        CommercialProductDefinition $product,
    ): bool {
        foreach ($addon->entitlementBindings as $binding) {
            if (! in_array($binding['entitlement_reference'], $product->entitlementReferences, true)) {
                continue;
            }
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
                if (! is_array($decoded) || array_is_list($decoded)) {
                    throw new InvalidArgumentException('Purchased add-on entitlement binding is unavailable.');
                }
                $entitlement = CommercialEntitlementDefinition::fromArray($decoded);
            } catch (JsonException|InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Purchased add-on entitlement binding is unavailable.',
                    previous: $exception);
            }
            if ($entitlement->valueType === 'boolean') {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,mixed> */
    private function decodeTerms(string $encoded): array
    {
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Purchased add-on accepted terms are unavailable.', previous: $exception);
        }
        if (! is_array($terms) || array_is_list($terms)) {
            throw new InvalidArgumentException('Purchased add-on accepted terms are unavailable.');
        }
        $result = [];
        foreach ($terms as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Purchased add-on accepted terms are unavailable.');
            }
            $result[$key] = $value;
        }

        return $result;
    }

    /** @return array{CommercialProductDefinition,string} */
    private function publishedProduct(object $subscription): array
    {
        $row = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $this->stringValue(
                $this->rowValue($subscription, 'product_reference'), 'Subscription product reference',
            ))
            ->where('versions.version', $this->integerValue($this->rowValue($subscription, 'product_version')))
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->select(['versions.id', 'versions.definition'])
            ->first();
        if ($row === null || ! is_string($row->definition)) {
            throw new InvalidArgumentException('Commercial subscription product is unavailable.');
        }
        try {
            $decoded = json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial subscription product is unavailable.', previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Commercial subscription product is unavailable.');
        }
        $product = CommercialProductDefinition::fromArray($decoded);
        if ($product->family !== CommercialSubscriptionFamily::from($this->stringValue(
            $this->rowValue($subscription, 'family'), 'Commercial subscription family',
        ))) {
            throw new InvalidArgumentException('Commercial subscription product family is unavailable.');
        }

        return [$product, $this->stringValue($row->id, 'Commercial Product version identity')];
    }

    private function assertCommercialAccount(string $reference): void
    {
        if (! DB::table('commercial_accounts')->where('stable_reference', $reference)->exists()) {
            throw new InvalidArgumentException('Commercial account is unavailable.');
        }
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
        if (! is_array($terms)) {
            throw new InvalidArgumentException('Subscription accepted terms are unavailable.');
        }
        $acceptedTerms = [];
        foreach ($terms as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Subscription accepted terms are unavailable.');
            }
            $acceptedTerms[$key] = $value;
        }
        $until = $this->rowValue($row, 'effective_until');
        $definition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::from($this->stringValue($this->rowValue($row, 'family'), 'Subscription family')),
            $this->stringValue($this->rowValue($row, 'subject_reference'), 'Subscription subject'),
            $this->stringValue($this->rowValue($row, 'commercial_account_reference'), 'Commercial account'),
            $this->stringValue($this->rowValue($row, 'product_reference'), 'Subscription product'),
            $this->integerValue($this->rowValue($row, 'product_version')),
            $acceptedTerms,
            new \DateTimeImmutable($this->stringValue($this->rowValue($row, 'effective_from'), 'Subscription start')),
            $until === null ? null : new \DateTimeImmutable($this->stringValue($until, 'Subscription end')),
        );
        $fingerprint = $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
            'Subscription accepted terms fingerprint');
        if (! hash_equals($fingerprint, $definition->termsFingerprint())) {
            throw new InvalidArgumentException('Subscription accepted terms integrity check failed.');
        }

        return $acceptedTerms;
    }

    /** @return array<string,mixed> */
    private function definitionSnapshot(string $id, CommercialSubscriptionDefinition $definition,
        CommercialSubscriptionState $state, int $revision, ?string $replacesSubscriptionId = null): array
    {
        $snapshot = [
            'subscription_id' => $id,
            'family' => $definition->family->value,
            'subject_reference' => $definition->subjectReference,
            'commercial_account_reference' => $definition->commercialAccountReference,
            'product_reference' => $definition->productReference,
            'product_version' => $definition->productVersion,
            'accepted_terms' => $definition->acceptedTerms,
            'accepted_terms_fingerprint' => $definition->termsFingerprint(),
            'effective_from' => $definition->effectiveFrom->format(DATE_ATOM),
            'effective_until' => $definition->effectiveUntil?->format(DATE_ATOM),
            'state' => $state->value,
            'revision' => $revision,
        ];
        if ($replacesSubscriptionId !== null) {
            $snapshot['replaces_subscription_id'] = $replacesSubscriptionId;
        }

        return $snapshot;
    }

    /** @return array<string,mixed> */
    private function rowSnapshot(object $row, CommercialSubscriptionState $state, int $revision): array
    {
        return [
            'subscription_id' => $this->stringValue($this->rowValue($row, 'id'), 'Commercial subscription identity'),
            'family' => $this->stringValue($this->rowValue($row, 'family'), 'Commercial subscription family'),
            'subject_reference' => $this->stringValue($this->rowValue($row, 'subject_reference'),
                'Commercial subscription subject'),
            'commercial_account_reference' => $this->stringValue($this->rowValue($row, 'commercial_account_reference'),
                'Commercial account'),
            'product_reference' => $this->stringValue($this->rowValue($row, 'product_reference'),
                'Commercial subscription product'),
            'product_version' => $this->integerValue($this->rowValue($row, 'product_version')),
            'accepted_terms_fingerprint' => $this->stringValue($this->rowValue($row, 'accepted_terms_fingerprint'),
                'Commercial subscription terms fingerprint'),
            'replaces_subscription_id' => $this->rowValue($row, 'replaces_subscription_id'),
            'state' => $state->value,
            'revision' => $revision,
        ];
    }

    /** @param array<string,mixed> $snapshot */
    private function history(string $subscriptionId, int $revision, ?CommercialSubscriptionState $from,
        CommercialSubscriptionState $to, CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        try {
            $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial subscription history is unavailable.', previous: $exception);
        }
        DB::table('commercial_subscription_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'subscription_id' => $subscriptionId,
            'revision' => $revision,
            'from_state' => $from?->value,
            'to_state' => $to->value,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'snapshot' => $encoded,
            'recorded_at' => now(),
        ]);
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || preg_match('//u', $reason) !== 1
            || mb_strlen($reason) > 500 || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Commercial subscription reason is unavailable.');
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
