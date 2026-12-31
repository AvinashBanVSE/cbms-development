<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Applies an authoritative decision only when it binds the exact policy, version and event context. */
final readonly class EvidenceBackedNotificationPolicyApplicabilityResolver implements NotificationPolicyApplicabilityResolver
{
    public function __construct(private NotificationPolicyApplicabilityEvidenceReader $evidence) {}

    public function isApplicable(
        NotificationPolicyRuntimeSelection $policy,
        NotificationEventOccurrence $occurrence,
    ): bool {
        $context = $occurrence->context['type'] ?? null;
        $contextReference = $occurrence->context['reference'] ?? null;
        if (! is_string($context) || ! is_string($contextReference)) {
            throw new InvalidArgumentException('Notification policy applicability context is unavailable.');
        }

        $evidence = $this->evidence->forPolicyOccurrence($policy, $occurrence);
        if ($evidence === null
            || $evidence->policyId->value !== $policy->policyId->value
            || $evidence->policyVersionId->value !== $policy->versionId->value
            || $evidence->effectiveGeneration !== $policy->effectiveGeneration
            || $evidence->occurrenceId->value !== $occurrence->id->value
            || $evidence->context !== $context
            || $evidence->contextReference !== $contextReference
            || $evidence->applicability !== $policy->configuration->applicability
            || $evidence->evaluatedAt->lt($occurrence->occurredAt)) {
            throw new InvalidArgumentException('Notification policy applicability authority is unavailable.');
        }

        return $evidence->applicable;
    }
}
