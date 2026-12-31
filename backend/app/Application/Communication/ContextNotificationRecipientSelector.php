<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves only authoritative recipients for the exact event context. */
final readonly class ContextNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(private NotificationContextRecipientEligibilityReader $eligibility) {}

    public function family(): string
    {
        return 'context';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family()) {
            throw new InvalidArgumentException('Notification recipient selector family is unavailable.');
        }
        $candidates = $this->eligibility->eligibleInExactContext(
            $request->capability->context,
            $request->context['reference'],
            $request->purpose,
            $request->capability->eventTimeBasis,
            $request->occurredAt,
        );
        if (! array_is_list($candidates)) {
            throw new InvalidArgumentException('Notification context eligibility is unavailable.');
        }
        foreach ($candidates as $candidate) {
            if (! $candidate instanceof NotificationRecipientCandidate
                || $candidate->context !== $request->capability->context
                || $candidate->contextReference !== $request->context['reference']) {
                throw new InvalidArgumentException('Notification context eligibility is unavailable.');
            }
        }

        return $candidates;
    }
}
