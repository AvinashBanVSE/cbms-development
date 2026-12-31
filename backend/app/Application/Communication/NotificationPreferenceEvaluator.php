<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Evaluates registered applicable preferences without granting consent, authority or channel availability. */
final class NotificationPreferenceEvaluator
{
    /** @param list<NotificationPreferenceFact> $facts */
    public function evaluate(
        string $recipientAccountReference,
        string $purpose,
        string $channel,
        array $facts,
    ): NotificationPreferenceEvaluation {
        foreach ([$recipientAccountReference, $purpose, $channel] as $reference) {
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Notification preference evaluation is unavailable.');
            }
        }
        if (! array_is_list($facts)) {
            throw new InvalidArgumentException('Notification preference facts are unavailable.');
        }

        $decision = NotificationPreferenceDecision::NotConfigured;
        $evidence = [];
        $scopes = [];
        foreach ($facts as $fact) {
            if (! $fact instanceof NotificationPreferenceFact
                || $fact->recipientAccountReference !== $recipientAccountReference) {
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
            $purpose,
            $channel,
            $decision,
            $evidence,
        );
    }
}
