<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Composes current exact-scope consent and preference checks for one resolved account candidate. */
final readonly class NotificationRecipientDeliveryEligibilityService
{
    public function __construct(
        private NotificationConsentAssessmentService $consent,
        private NotificationPreferenceAssessmentService $preferences,
    ) {}

    public function assess(
        NotificationRecipientDeliveryEligibilityRequest $request,
    ): NotificationRecipientDeliveryEligibilityResult {
        $consent = $this->consent->assess($request->consentScope, $request->at);
        if (! in_array($consent->outcome, [
            NotificationConsentOutcome::NotRequired,
            NotificationConsentOutcome::ValidConsent,
        ], true)) {
            return new NotificationRecipientDeliveryEligibilityResult(false, $consent, null);
        }

        $preference = $this->preferences->assess(
            $request->candidate->reference,
            $request->consentScope->accountContextReference,
            $request->consentScope->purpose,
            $request->consentScope->channel,
            $request->applicablePreferenceScopeReferences,
        );

        return new NotificationRecipientDeliveryEligibilityResult(
            $preference->decision !== NotificationPreferenceDecision::Disabled,
            $consent,
            $preference,
        );
    }
}
