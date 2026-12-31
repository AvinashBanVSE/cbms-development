<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves only a registered record relationship with exact target and context evidence. */
final readonly class RecordNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(private NotificationRecordRecipientEligibilityReader $eligibility) {}

    public function family(): string
    {
        return 'record';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family() || $request->recordReference === null) {
            throw new InvalidArgumentException('Notification record recipient context is unavailable.');
        }
        $evidence = $this->eligibility->eligibleForRecord(
            $request->recordReference,
            $request->capability->context,
            $request->context['reference'],
            $request->purpose,
            $request->capability->eventTimeBasis,
            $request->occurredAt,
        );
        if (! array_is_list($evidence)) {
            throw new InvalidArgumentException('Notification record recipient evidence is unavailable.');
        }
        $candidates = [];
        foreach ($evidence as $entry) {
            if (! $entry instanceof NotificationRecordRecipientEligibilityEvidence
                || $entry->recordReference !== $request->recordReference
                || $entry->context !== $request->capability->context
                || $entry->contextReference !== $request->context['reference']
                || $entry->candidate->context !== $request->capability->context
                || $entry->candidate->contextReference !== $request->context['reference']) {
                throw new InvalidArgumentException('Notification record recipient evidence is unavailable.');
            }
            $candidates[] = $entry->candidate;
        }

        return $candidates;
    }
}
