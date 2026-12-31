<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Consent and preference result only; this does not establish endpoint, sender or provider qualification. */
final readonly class NotificationRecipientDeliveryEligibilityResult
{
    public function __construct(
        public bool $eligible,
        public NotificationConsentEvaluation $consent,
        public ?NotificationPreferenceEvaluation $preference,
    ) {}
}
