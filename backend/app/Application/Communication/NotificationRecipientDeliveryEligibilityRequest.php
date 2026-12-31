<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Exact candidate and delivery scope needed for independent consent and preference evaluation. */
final readonly class NotificationRecipientDeliveryEligibilityRequest
{
    /** @param array<string,list<string>> $applicablePreferenceScopeReferences */
    public function __construct(
        public NotificationRecipientCandidate $candidate,
        public NotificationConsentScope $consentScope,
        public array $applicablePreferenceScopeReferences,
        public CarbonImmutable $at,
    ) {
        if ($candidate->reference !== $consentScope->recipientAccountReference) {
            throw new InvalidArgumentException('Notification recipient delivery scope is unavailable.');
        }
        foreach ($applicablePreferenceScopeReferences as $level => $references) {
            if (! is_string($level) || ! is_array($references) || ! array_is_list($references)) {
                throw new InvalidArgumentException('Notification preference scope applicability is unavailable.');
            }
        }
    }
}
