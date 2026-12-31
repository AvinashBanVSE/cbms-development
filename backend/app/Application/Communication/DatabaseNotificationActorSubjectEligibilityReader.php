<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;

/** Binds only an explicitly persisted human actor or subject to independent account/context facts. */
final readonly class DatabaseNotificationActorSubjectEligibilityReader implements NotificationActorSubjectEligibilityReader
{
    public function __construct(private NotificationSpecificUserEligibilityReader $accounts) {}

    public function eligibleCandidate(
        string $referenceKind,
        string $reference,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): ?NotificationRecipientCandidate {
        if (! in_array($referenceKind, ['actor', 'subject'], true)) {
            return null;
        }

        return $this->accounts->eligibleCandidate(
            $reference, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt,
        );
    }
}
