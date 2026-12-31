<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Evaluates registered applicable preferences without granting consent, authority or channel availability. */
final class NotificationPreferenceEvaluator
{
    /** @param list<NotificationPreferenceFact> $facts
     * @param array<string,list<string>> $applicableScopeReferences
     */
    public function evaluate(
        string $recipientAccountReference,
        string $accountContextReference,
        string $purpose,
        string $channel,
        array $facts,
        array $applicableScopeReferences = [],
    ): NotificationPreferenceEvaluation {
        foreach ([$recipientAccountReference, $accountContextReference, $purpose, $channel] as $reference) {
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Notification preference evaluation is unavailable.');
            }
        }
        if (! array_is_list($facts)) {
            throw new InvalidArgumentException('Notification preference facts are unavailable.');
        }
        foreach ($applicableScopeReferences as $level => $references) {
            if (! in_array($level, ['global', 'module', 'resource', 'event', 'purpose', 'channel', 'event_channel'], true)
                || ! is_array($references) || ! array_is_list($references)) {
                throw new InvalidArgumentException('Notification preference scope applicability is unavailable.');
            }
            foreach ($references as $reference) {
                if (! is_string($reference)
                    || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                    throw new InvalidArgumentException('Notification preference scope applicability is unavailable.');
                }
            }
        }
        $applicableScopeReferences['global'] = ['global'];
        $applicableScopeReferences['purpose'] = array_values(array_unique([
            ...($applicableScopeReferences['purpose'] ?? []), $purpose,
        ]));
        $applicableScopeReferences['channel'] = array_values(array_unique([
            ...($applicableScopeReferences['channel'] ?? []), $channel,
        ]));

        $decision = NotificationPreferenceDecision::NotConfigured;
        $evidence = [];
        $scopes = [];
        foreach ($facts as $fact) {
            if (! $fact instanceof NotificationPreferenceFact
                || $fact->recipientAccountReference !== $recipientAccountReference
                || $fact->accountContextReference !== $accountContextReference
                || ! in_array($fact->scopeReference, $applicableScopeReferences[$fact->scopeLevel] ?? [], true)) {
                throw new InvalidArgumentException('Notification preference facts are unavailable.');
            }
            $scope = $fact->scopeLevel.'|'.$fact->scopeReference;
            if (isset($scopes[$scope])) {
                throw new InvalidArgumentException('Notification preference facts are ambiguous.');
            }
            $scopes[$scope] = true;
            $evidence[] = $fact->evidenceReference;
            if ($fact->value === NotificationPreferenceValue::Disable) {
                $decision = NotificationPreferenceDecision::Disabled;
            } elseif ($fact->value === NotificationPreferenceValue::Allow
                && $decision !== NotificationPreferenceDecision::Disabled) {
                $decision = NotificationPreferenceDecision::Allowed;
            }
        }

        $evidence = array_values(array_unique($evidence));
        sort($evidence, SORT_STRING);

        return new NotificationPreferenceEvaluation(
            $recipientAccountReference,
            $accountContextReference,
            $purpose,
            $channel,
            $decision,
            $evidence,
        );
    }
}
