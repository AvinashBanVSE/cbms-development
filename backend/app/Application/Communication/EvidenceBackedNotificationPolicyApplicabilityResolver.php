<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Applies an authoritative decision only when it binds the exact policy, version and event context. */
final readonly class EvidenceBackedNotificationPolicyApplicabilityResolver implements NotificationPolicyApplicabilityResolver
{
    public function __construct(private ?NotificationPolicyApplicabilityEvidenceReader $evidence = null) {}

    public function isApplicable(
        NotificationPolicyRuntimeSelection $policy,
        NotificationEventOccurrence $occurrence,
    ): bool {
        $context = $occurrence->context['type'] ?? null;
        $contextReference = $occurrence->context['reference'] ?? null;
        if (! is_string($context) || ! is_string($contextReference)) {
            throw new InvalidArgumentException('Notification policy applicability context is unavailable.');
        }

        // Self is scoped to the policy's exact persisted owner. It does not
        // follow parent/child relationships or infer membership from a role.
        if (($policy->configuration->applicability['mode'] ?? null) === 'self') {
            if ($policy->owner === null) {
                throw new InvalidArgumentException('Notification policy applicability authority is unavailable.');
            }

            return $policy->owner->type === $context && $policy->owner->id->value === $contextReference;
        }

        // Selected Entities and Current Snapshot are immutable exact target
        // lists in the effective policy configuration. Neither expands through
        // hierarchy or later membership changes, so exact identity comparison
        // needs no inferred membership fallback.
        if (in_array($policy->configuration->applicability['mode'] ?? null,
            ['selected_entities', 'current_snapshot'], true)) {
            $entityIds = $policy->configuration->applicability['entity_ids'] ?? null;
            if (! is_array($entityIds) || ! array_is_list($entityIds)) {
                throw new InvalidArgumentException('Notification policy applicability authority is unavailable.');
            }

            return in_array($contextReference, $entityIds, true);
        }

        $evidence = $this->evidence?->forPolicyOccurrence($policy, $occurrence);
        if ($evidence === null
            || $evidence->policyId->value !== $policy->policyId->value
            || $evidence->policyVersionId->value !== $policy->versionId->value
            || $evidence->effectiveGeneration !== $policy->effectiveGeneration
            || $evidence->occurrenceId->value !== $occurrence->id->value
            || $evidence->context !== $context
            || $evidence->contextReference !== $contextReference
            || $evidence->applicability !== $policy->configuration->applicability
            || $evidence->evaluatedAt->lt($occurrence->occurredAt)
            || $evidence->evaluatedAt->greaterThan(CarbonImmutable::now('UTC'))) {
            throw new InvalidArgumentException('Notification policy applicability authority is unavailable.');
        }

        return $evidence->applicable;
    }
}
