<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialOrderDefinition;
use App\Application\Commercial\CommercialOrderExecutionEvidence;
use App\Application\Commercial\CommercialOrderStore;
use App\Application\Commercial\CommercialSubscriptionActivationBinding;
use App\Application\Commercial\CommercialSubscriptionActivationEvidenceVerifier;
use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use App\Application\Commercial\CommercialSubscriptionRestorationEligibilityEvidenceVerifier;
use App\Application\Commercial\CommercialSubscriptionState;
use App\Application\Commercial\CommercialSubscriptionStore;
use App\Application\Commercial\CommercialTrialConversionAcceptanceEvidenceVerifier;
use App\Application\Commercial\CommercialTrialConversionCapacityEvidenceVerifier;
use App\Application\Commercial\CommercialTrialRepeatEligibilityEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialTrialConversionAcceptanceEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialTrialConversionCapacityEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialTrialRepeatEligibilityEvidenceVerifier;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Explicit test-only subscription store and activation evidence fixture. */
final class CommercialSubscriptionTestSupport
{
    public static function store(
        AuthorityChangeGuard $authority,
        ?CommercialTrialRepeatEligibilityEvidenceVerifier $trialRepeatVerifier = null,
        ?CommercialTrialConversionAcceptanceEvidenceVerifier $trialConversionVerifier = null,
        ?CommercialSubscriptionActivationEvidenceVerifier $activationVerifier = null,
        ?CommercialSubscriptionRestorationEligibilityEvidenceVerifier $restorationVerifier = null,
        ?CommercialTrialConversionCapacityEvidenceVerifier $trialConversionCapacityVerifier = null,
    ): CommercialSubscriptionStore {
        return new CommercialSubscriptionStore(
            $authority,
            $trialRepeatVerifier ?? new FailClosedCommercialTrialRepeatEligibilityEvidenceVerifier,
            $trialConversionVerifier ?? new FailClosedCommercialTrialConversionAcceptanceEvidenceVerifier,
            $activationVerifier ?? new AcceptingCommercialSubscriptionActivationEvidenceVerifier,
            $restorationVerifier ?? new AcceptingCommercialSubscriptionRestorationEligibilityEvidenceVerifier,
            $trialConversionCapacityVerifier ?? new FailClosedCommercialTrialConversionCapacityEvidenceVerifier,
        );
    }

    public static function activate(
        CommercialSubscriptionStore $store,
        CanonicalIdentifier $subscription,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return $store->transition($subscription, $expectedRevision, CommercialSubscriptionState::Active,
            $actor, $reason, self::activationBinding($subscription, $expectedRevision, $actor));
    }

    public static function activationBinding(
        CanonicalIdentifier $subscription,
        int $expectedRevision,
        CanonicalIdentifier $actor,
    ): CommercialSubscriptionActivationBinding {
        $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->first();
        if ($row === null || ! is_string($row->accepted_terms) || ! is_string($row->effective_from)
            || ! is_string($row->family) || ! is_string($row->subject_reference)
            || ! is_string($row->commercial_account_reference) || ! is_string($row->product_reference)
            || ! is_numeric($row->product_version)) {
            throw new InvalidArgumentException('Commercial subscription test fixture is unavailable.');
        }
        try {
            $terms = json_decode($row->accepted_terms, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial subscription test fixture is unavailable.', previous: $exception);
        }
        if (! is_array($terms) || array_is_list($terms)) {
            throw new InvalidArgumentException('Commercial subscription test fixture is unavailable.');
        }
        $definition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::from($row->family),
            $row->subject_reference,
            $row->commercial_account_reference,
            $row->product_reference,
            (int) $row->product_version,
            $terms,
            new \DateTimeImmutable($row->effective_from),
            is_string($row->effective_until) ? new \DateTimeImmutable($row->effective_until) : null,
        );

        return new CommercialSubscriptionActivationBinding(
            $subscription,
            $expectedRevision,
            $definition,
            $actor,
            'test.activation-condition',
            'test.activation-evidence',
        );
    }

    /** Execute accepted end-of-term cancellation through its real Order path with test-only evidence. */
    public static function cancelAtTermEnd(
        AuthorityChangeGuard $authority,
        CanonicalIdentifier $subscription,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->first();
        if ($row === null || ! is_string($row->subject_reference)
            || ! is_string($row->commercial_account_reference)
            || ! is_string($row->accepted_terms_fingerprint) || ! is_string($row->effective_until)) {
            throw new InvalidArgumentException('Commercial subscription test cancellation fixture is unavailable.');
        }
        $account = DB::table('commercial_accounts')->where('stable_reference', $row->commercial_account_reference)
            ->first(['provider_context_reference']);
        if ($account === null || ! is_string($account->provider_context_reference)) {
            throw new InvalidArgumentException('Commercial subscription test cancellation fixture is unavailable.');
        }
        $orderTerms = [
            'change_type' => 'cancellation',
            'source_revision' => $expectedRevision,
            'source_terms' => $row->accepted_terms_fingerprint,
            'current_subscription_id' => $subscription->value,
            'accepted_terms' => ['cancellation_reference' => 'test.accepted.end-of-term'],
        ];
        $definition = new CommercialOrderDefinition(
            $account->provider_context_reference,
            $row->commercial_account_reference,
            $row->subject_reference,
            'subscription.cancellation',
            $orderTerms,
            new \DateTimeImmutable($row->effective_until),
            null,
            'test.subscription-cancellation.'.$subscription->value.'.'.$expectedRevision,
        );
        $orders = new CommercialOrderStore($authority);
        $order = $orders->createDraft($definition, $actor, $reason);
        $orders->submit($order, 1, $actor, $reason);
        $orders->complete($order, 2, new CommercialOrderExecutionEvidence(
            'subscription.cancellation', $definition->termsFingerprint,
            'test.subscription-cancellation-result.'.$subscription->value.'.'.$expectedRevision,
        ), $actor, $reason);

        return $expectedRevision + 1;
    }
}
