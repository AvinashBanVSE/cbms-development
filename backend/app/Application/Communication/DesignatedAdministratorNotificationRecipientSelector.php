<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves only the exact designated administrator fact; never falls back to an Owner or other administrator. */
final readonly class DesignatedAdministratorNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(private NotificationDesignatedAdministratorEligibilityReader $eligibility) {}

    public function family(): string
    {
        return 'designated_administrator';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family()) {
            throw new InvalidArgumentException('Notification recipient selector family is unavailable.');
        }
        $candidate = $this->eligibility->designatedAdministrator(
            $request->capability->context,
            $request->context['reference'],
            $request->purpose,
            $request->capability->eventTimeBasis,
            $request->occurredAt,
        );
        if ($candidate === null || $candidate->context !== $request->capability->context
            || $candidate->contextReference !== $request->context['reference']) {
            throw new InvalidArgumentException('Designated notification administrator is unavailable.');
        }

        return [$candidate];
    }
}
