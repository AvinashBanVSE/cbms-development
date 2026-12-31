<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves only a role reference carried by a trusted event field through current authority facts. */
final readonly class RoleNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(
        private NotificationRoleRecipientEligibilityReader $eligibility,
        private string $roleReferenceField,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.]{0,99}$/D', $roleReferenceField) !== 1) {
            throw new InvalidArgumentException('Notification role reference field is unavailable.');
        }
    }

    public function family(): string
    {
        return 'role';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family()) {
            throw new InvalidArgumentException('Notification recipient selector family is unavailable.');
        }
        $roleReference = $request->payload[$this->roleReferenceField] ?? null;
        if (! is_string($roleReference)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $roleReference) !== 1) {
            throw new InvalidArgumentException('Explicit notification role reference is unavailable.');
        }

        $candidates = $this->eligibility->eligibleCandidates(
            $roleReference,
            $request->capability->context,
            $request->context['reference'],
            $request->purpose,
            $request->capability->eventTimeBasis,
            $request->occurredAt,
        );
        if (! array_is_list($candidates)) {
            throw new InvalidArgumentException('Notification role eligibility is unavailable.');
        }
        foreach ($candidates as $candidate) {
            if (! $candidate instanceof NotificationRecipientCandidate
                || $candidate->context !== $request->capability->context
                || $candidate->contextReference !== $request->context['reference']) {
                throw new InvalidArgumentException('Notification role eligibility is unavailable.');
            }
        }

        return $candidates;
    }
}
