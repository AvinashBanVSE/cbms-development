<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves only an explicitly referenced external identity with authoritative destination evidence. */
final readonly class ExternalNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(
        private NotificationExternalRecipientEligibilityReader $eligibility,
        private string $externalRecipientReferenceField,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.]{0,99}$/D', $externalRecipientReferenceField) !== 1) {
            throw new InvalidArgumentException('Notification external recipient field is unavailable.');
        }
    }

    public function family(): string
    {
        return 'external';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family()) {
            throw new InvalidArgumentException('Notification recipient selector family is unavailable.');
        }
        $reference = $request->payload[$this->externalRecipientReferenceField] ?? null;
        if (! is_string($reference) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
            throw new InvalidArgumentException('Explicit external recipient reference is unavailable.');
        }
        $candidate = $this->eligibility->verifiedCandidate(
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
            throw new InvalidArgumentException('External notification recipient verification is unavailable.');
        }

        return [$candidate];
    }
}
