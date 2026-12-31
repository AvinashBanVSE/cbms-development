<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves only the exact account identity named by a trusted event field. */
final readonly class SpecificUserNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(
        private NotificationSpecificUserEligibilityReader $eligibility,
        private string $accountReferenceField,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.]{0,99}$/D', $accountReferenceField) !== 1) {
            throw new InvalidArgumentException('Notification account reference field is unavailable.');
        }
    }

    public function family(): string
    {
        return 'specific_user';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family()) {
            throw new InvalidArgumentException('Notification recipient selector family is unavailable.');
        }
        $accountReference = $request->payload[$this->accountReferenceField] ?? null;
        if (! is_string($accountReference)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $accountReference) !== 1) {
            throw new InvalidArgumentException('Explicit notification account reference is unavailable.');
        }

        $candidate = $this->eligibility->eligibleCandidate(
            $accountReference,
            $request->capability->context,
            $request->context['reference'],
            $request->purpose,
            $request->capability->eventTimeBasis,
            $request->occurredAt,
        );
        if ($candidate === null || $candidate->reference !== $accountReference
            || $candidate->context !== $request->capability->context
            || $candidate->contextReference !== $request->context['reference']) {
            throw new InvalidArgumentException('Notification account eligibility is unavailable.');
        }

        return [$candidate];
    }
}
