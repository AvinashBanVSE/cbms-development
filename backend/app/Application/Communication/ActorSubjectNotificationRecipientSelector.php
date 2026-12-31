<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves exactly one persisted occurrence identity; system actors receive no human-recipient inference. */
final readonly class ActorSubjectNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(
        private NotificationActorSubjectEligibilityReader $eligibility,
        private string $referenceKind,
    ) {
        if (! in_array($referenceKind, ['actor', 'subject'], true)) {
            throw new InvalidArgumentException('Notification occurrence identity kind is unavailable.');
        }
    }

    public function family(): string
    {
        return 'actor_subject';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family()) {
            throw new InvalidArgumentException('Notification recipient selector family is unavailable.');
        }
        $reference = $this->referenceKind === 'actor' ? $request->actorReference : $request->subjectReference;
        if ($reference === null) {
            throw new InvalidArgumentException('Notification occurrence identity is unavailable.');
        }
        $candidate = $this->eligibility->eligibleCandidate(
            $this->referenceKind,
            $reference,
            $request->capability->context,
            $request->context['reference'],
            $request->purpose,
            $request->capability->eventTimeBasis,
            $request->occurredAt,
        );
        if ($candidate === null || $candidate->reference !== $reference
            || $candidate->context !== $request->capability->context
            || $candidate->contextReference !== $request->context['reference']) {
            throw new InvalidArgumentException('Notification occurrence recipient eligibility is unavailable.');
        }

        return [$candidate];
    }
}
