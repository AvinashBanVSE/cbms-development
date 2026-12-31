<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Enforces the source-owned trial uniqueness boundary without selecting a
 * product, inventing a duration or granting an entitlement.
 */
final class CommercialTrialEligibilityGuard
{
    public function __construct(
        private readonly CommercialTrialRepeatEligibilityEvidenceVerifier $repeatVerifier = new FailClosedCommercialTrialRepeatEligibilityEvidenceVerifier,
    ) {}

    /** @param array<string,mixed> $acceptedTerms */
    public function assertCanActivate(
        CommercialSubscriptionFamily $family,
        string $subjectReference,
        string $currentSubscriptionId,
        array $acceptedTerms,
        string $acceptedTermsFingerprint,
    ): void {
        if ($subjectReference === '' || trim($subjectReference) !== $subjectReference
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $subjectReference) !== 1) {
            throw new InvalidArgumentException('Commercial trial subject is unavailable.');
        }

        $priorTrialRows = DB::table('commercial_subscription_history as history')
            ->join('commercial_subscriptions as subscriptions', 'subscriptions.id', '=', 'history.subscription_id')
            ->where('subscriptions.family', $family->value)
            ->where('subscriptions.subject_reference', $subjectReference)
            ->where('subscriptions.id', '!=', $currentSubscriptionId)
            ->where('history.to_state', CommercialSubscriptionState::Trial->value)
            ->distinct()->orderBy('subscriptions.id')->get(['subscriptions.id']);
        $priorTrials = [];
        foreach ($priorTrialRows as $priorTrial) {
            $priorTrialId = get_object_vars($priorTrial)['id'] ?? null;
            if (! is_string($priorTrialId)) {
                throw new InvalidArgumentException('Commercial trial eligibility history is unavailable.');
            }
            $priorTrials[] = $priorTrialId;
        }
        if ($priorTrials !== []) {
            $eligibilityReference = $acceptedTerms['trial_repeat_eligibility_reference'] ?? null;
            $activationEvidence = $acceptedTerms['trial_repeat_activation_evidence'] ?? null;
            if (! is_string($eligibilityReference) || ! is_string($activationEvidence)) {
                throw new InvalidArgumentException('Commercial trial eligibility is unavailable.');
            }
            if (preg_match('/^[a-f0-9]{64}$/D', $acceptedTermsFingerprint) !== 1) {
                throw new InvalidArgumentException('Commercial trial eligibility is unavailable.');
            }
            $this->repeatVerifier->verify(new CommercialTrialRepeatEligibilityBinding(
                $family, $subjectReference,
                CanonicalIdentifier::fromString($currentSubscriptionId),
                $priorTrials, $acceptedTermsFingerprint, $eligibilityReference, $activationEvidence,
            ));
        }

        $anotherOpenSubscription = DB::table('commercial_subscriptions')
            ->where('family', $family->value)
            ->where('subject_reference', $subjectReference)
            ->where('id', '!=', $currentSubscriptionId)
            ->whereIn('state', [
                CommercialSubscriptionState::PendingActivation->value,
                CommercialSubscriptionState::Trial->value,
                CommercialSubscriptionState::Active->value,
                CommercialSubscriptionState::GracePeriod->value,
                CommercialSubscriptionState::Suspended->value,
            ])->exists();
        if ($anotherOpenSubscription) {
            throw new InvalidArgumentException('Commercial subject has another open subscription.');
        }
    }
}
