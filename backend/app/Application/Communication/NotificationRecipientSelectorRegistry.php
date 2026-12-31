<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Development-controlled selector implementations; runtime policy cannot register executable behavior. */
final class NotificationRecipientSelectorRegistry
{
    /** @var array<string,NotificationRecipientSelector> */
    private array $capabilitySelectors = [];

    /** Register a development-controlled selector for one exact event capability. */
    public function registerForCapability(
        NotificationRecipientCapabilityContract $capability,
        NotificationRecipientSelector $selector,
    ): void
    {
        if ($selector->family() !== $capability->selectorFamily) {
            throw new InvalidArgumentException('Notification recipient selector capability is unavailable.');
        }
        $key = $this->capabilityKey($capability);
        $existing = $this->capabilitySelectors[$key] ?? null;
        if ($existing !== null && $existing !== $selector) {
            throw new InvalidArgumentException('Notification recipient selector capability is already registered.');
        }
        $this->capabilitySelectors[$key] = $selector;
    }

    public function resolve(NotificationRecipientSelectionRequest $request): NotificationRecipientSelection
    {
        $selector = $this->capabilitySelectors[$this->capabilityKey($request->capability)] ?? null;
        if ($selector === null) {
            throw new InvalidArgumentException('Notification recipient selector is unavailable.');
        }
        if ($selector->family() !== $request->capability->selectorFamily) {
            throw new InvalidArgumentException('Notification recipient selector capability is unavailable.');
        }
        $candidates = $selector->resolve($request);
        if (! array_is_list($candidates)) {
            throw new InvalidArgumentException('Notification recipient candidates are unavailable.');
        }
        $unique = [];
        foreach ($candidates as $candidate) {
            if (! $candidate instanceof NotificationRecipientCandidate
                || $candidate->context !== $request->capability->context
                || $candidate->contextReference !== $request->context['reference']) {
                throw new InvalidArgumentException('Notification recipient candidate context is unavailable.');
            }
            $existing = $unique[$candidate->reference] ?? null;
            if ($existing !== null && $existing->eligibilityEvidenceReference !== $candidate->eligibilityEvidenceReference) {
                throw new InvalidArgumentException('Notification recipient candidate evidence is ambiguous.');
            }
            $unique[$candidate->reference] = $candidate;
        }
        ksort($unique, SORT_STRING);

        return new NotificationRecipientSelection(
            $request->capability,
            $request->purpose,
            (string) $request->context['reference'],
            array_values($unique),
            $request->consumerReference,
        );
    }

    private function capabilityKey(NotificationRecipientCapabilityContract $capability): string
    {
        return hash('sha256', $capability->code."\0".json_encode($capability->toArray(), JSON_THROW_ON_ERROR));
    }
}
