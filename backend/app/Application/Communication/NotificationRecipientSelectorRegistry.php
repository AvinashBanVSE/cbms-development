<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Development-controlled selector implementations; runtime policy cannot register executable behavior. */
final class NotificationRecipientSelectorRegistry
{
    /** @var array<string,NotificationRecipientSelector> */
    private array $selectors = [];

    /** @var array<string,NotificationRecipientSelector> */
    private array $capabilitySelectors = [];

    public function register(NotificationRecipientSelector $selector): void
    {
        $family = $selector->family();
        if (! in_array($family, [
            'specific_user', 'role', 'designated_administrator', 'actor_subject', 'record',
            'assignment', 'context', 'workflow', 'external',
        ], true)) {
            throw new InvalidArgumentException('Notification recipient selector family is unavailable.');
        }
        $existing = $this->selectors[$family] ?? null;
        if ($existing !== null && $existing !== $selector) {
            throw new InvalidArgumentException('Notification recipient selector family is already registered.');
        }
        $this->selectors[$family] = $selector;
    }

    /** Register a development-controlled selector for one exact event capability. */
    public function registerForCapability(string $capability, NotificationRecipientSelector $selector): void
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $capability) !== 1
            || ! in_array($selector->family(), [
                'specific_user', 'role', 'designated_administrator', 'actor_subject', 'record',
                'assignment', 'context', 'workflow', 'external',
            ], true)) {
            throw new InvalidArgumentException('Notification recipient selector capability is unavailable.');
        }
        $existing = $this->capabilitySelectors[$capability] ?? null;
        if ($existing !== null && $existing !== $selector) {
            throw new InvalidArgumentException('Notification recipient selector capability is already registered.');
        }
        $this->capabilitySelectors[$capability] = $selector;
    }

    public function resolve(NotificationRecipientSelectionRequest $request): NotificationRecipientSelection
    {
        $selector = $this->capabilitySelectors[$request->capability->code]
            ?? $this->selectors[$request->capability->selectorFamily]
            ?? null;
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
        );
    }
}
