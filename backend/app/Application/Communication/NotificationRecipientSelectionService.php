<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Executes a registered event consumer's occurrence-to-selector workflow. */
final readonly class NotificationRecipientSelectionService
{
    public function __construct(
        private NotificationEventOccurrenceReader $occurrences,
        private NotificationRecipientSelectorRegistry $selectors,
        private string $consumerReference,
        private ?NotificationPolicyEffectiveVersionReader $policies = null,
        private NotificationPolicyApplicabilityResolver $applicability = new EvidenceBackedNotificationPolicyApplicabilityResolver,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $consumerReference) !== 1) {
            throw new InvalidArgumentException('Notification recipient selection consumer is unavailable.');
        }
    }

    public function consumerReference(): string
    {
        return $this->consumerReference;
    }

    /** Re-resolve one recipient from the exact occurrence and effective policy version before dispatch. */
    public function assertRecipientStillSelected(
        CanonicalIdentifier $occurrence,
        CanonicalIdentifier $policyVersion,
        string $recipientReference,
        string $context,
        string $contextReference,
        string $eligibilityEvidenceReference,
    ): void {
        $selection = $this->selectForPolicyVersion($occurrence, $policyVersion);
        if ($selection->context !== $context || $selection->contextReference !== $contextReference) {
            throw new InvalidArgumentException('Notification recipient selection scope is unavailable or stale.');
        }
        foreach ($selection->recipients as $candidate) {
            if ($candidate->reference === $recipientReference
                && $candidate->context === $context
                && $candidate->contextReference === $contextReference
                && $candidate->eligibilityEvidenceReference === $eligibilityEvidenceReference) {
                return;
            }
        }

        throw new InvalidArgumentException('Notification recipient is no longer selected by its registered consumer.');
    }

    /** @return list<NotificationPolicyRecipientSelection> */
    public function selectForEvent(
        CanonicalIdentifier $occurrence,
        ?string $subjectReference = null,
        ?string $assignmentReference = null,
        ?int $assignmentVersion = null,
        ?string $workflowReference = null,
        ?string $workflowStageReference = null,
        ?int $workflowStageVersion = null,
    ): array {
        if ($this->policies === null) {
            throw new InvalidArgumentException('Notification policy runtime reader is unavailable.');
        }
        $event = $this->occurrences->forRegisteredConsumer($occurrence, $this->consumerReference);
        $policies = $this->policies->activeForEvent(
            $event->definitionId, $event->definitionRevision, $event->purpose,
        );
        $results = [];
        foreach ($policies as $policy) {
            $results[] = new NotificationPolicyRecipientSelection(
                $policy,
                $this->selectUsingPolicy(
                    $event, $policy, $subjectReference, $assignmentReference, $assignmentVersion,
                    $workflowReference, $workflowStageReference, $workflowStageVersion,
                ),
            );
        }

        return $results;
    }

    /** Resolve selection from the exact active policy bound to this occurrence. */
    public function selectForPolicy(
        CanonicalIdentifier $occurrence,
        CanonicalIdentifier $policy,
        ?string $subjectReference = null,
        ?string $assignmentReference = null,
        ?int $assignmentVersion = null,
        ?string $workflowReference = null,
        ?string $workflowStageReference = null,
        ?int $workflowStageVersion = null,
    ): NotificationRecipientSelection {
        if ($this->policies === null) {
            throw new InvalidArgumentException('Notification policy runtime reader is unavailable.');
        }
        $event = $this->occurrences->forRegisteredConsumer($occurrence, $this->consumerReference);
        $selection = $this->policies->currentForPolicy($policy);
        if ($selection->policyId->value !== $policy->value) {
            throw new InvalidArgumentException('Notification occurrence does not match the active policy.');
        }

        return $this->selectUsingPolicy(
            $event, $selection, $subjectReference, $assignmentReference, $assignmentVersion,
            $workflowReference, $workflowStageReference, $workflowStageVersion,
        );
    }

    /** Resolve recipients only from the exact policy version bound to durable intent work. */
    public function selectForPolicyVersion(
        CanonicalIdentifier $occurrence,
        CanonicalIdentifier $version,
        ?string $subjectReference = null,
        ?string $assignmentReference = null,
        ?int $assignmentVersion = null,
        ?string $workflowReference = null,
        ?string $workflowStageReference = null,
        ?int $workflowStageVersion = null,
    ): NotificationRecipientSelection {
        if ($this->policies === null) {
            throw new InvalidArgumentException('Notification policy runtime reader is unavailable.');
        }
        $event = $this->occurrences->forRegisteredConsumer($occurrence, $this->consumerReference);
        $selection = $this->policies->currentForVersion($version);
        if ($selection->versionId->value !== $version->value) {
            throw new InvalidArgumentException('Notification policy version is no longer effective.');
        }

        return $this->selectUsingPolicy(
            $event, $selection, $subjectReference, $assignmentReference, $assignmentVersion,
            $workflowReference, $workflowStageReference, $workflowStageVersion,
        );
    }

    private function selectUsingPolicy(
        NotificationEventOccurrence $event,
        NotificationPolicyRuntimeSelection $selection,
        ?string $subjectReference,
        ?string $assignmentReference,
        ?int $assignmentVersion,
        ?string $workflowReference,
        ?string $workflowStageReference,
        ?int $workflowStageVersion,
    ): NotificationRecipientSelection {
        foreach ([
            [$subjectReference, $event->subjectReference],
            [$assignmentReference, $event->assignmentReference],
            [$assignmentVersion, $event->assignmentVersion],
            [$workflowReference, $event->workflowReference],
            [$workflowStageReference, $event->workflowStageReference],
            [$workflowStageVersion, $event->workflowStageVersion],
        ] as [$requested, $recorded]) {
            // Optional request facts may only narrow selection using facts already
            // persisted on this occurrence. A missing occurrence fact is not an
            // invitation for a caller to supply a replacement authority context.
            if ($requested !== null && $requested !== $recorded) {
                throw new InvalidArgumentException('Notification recipient selection facts conflict with the occurrence.');
            }
        }
        $subjectReference ??= $event->subjectReference;
        $assignmentReference ??= $event->assignmentReference;
        $assignmentVersion ??= $event->assignmentVersion;
        $workflowReference ??= $event->workflowReference;
        $workflowStageReference ??= $event->workflowStageReference;
        $workflowStageVersion ??= $event->workflowStageVersion;
        if ($event->definitionId->value !== $selection->configuration->eventDefinition->value
            || $event->definitionRevision !== $selection->configuration->eventDefinitionRevision
            || $event->purpose !== $selection->configuration->purpose
            || $event->definition->toArray() !== $selection->eventDefinition->toArray()) {
            throw new InvalidArgumentException('Notification occurrence does not match the active policy.');
        }
        $capabilityDefinition = $selection->eventDefinition->recipientCapabilityInventory[
            $selection->configuration->recipientCapability
        ] ?? null;
        if ($capabilityDefinition === null) {
            throw new InvalidArgumentException('Notification policy recipient capability is unavailable.');
        }
        $capability = NotificationRecipientCapabilityContract::fromArray(
            $selection->configuration->recipientCapability, $capabilityDefinition,
        );
        $request = $event->recipientSelectionRequest(
            $capability,
            $subjectReference,
            $assignmentReference,
            $assignmentVersion,
            $workflowReference,
            $workflowStageReference,
            $workflowStageVersion,
            $this->consumerReference,
        );
        if (! $this->applicability->isApplicable($selection, $event)) {
            return new NotificationRecipientSelection($capability, $event->purpose,
                (string) $event->context['reference'], [], $this->consumerReference);
        }
        $condition = (new NotificationConditionEvaluator)->evaluate(
            $selection->configuration->condition,
            $selection->eventDefinition,
            $selection->configuration->purpose,
            $event->payload,
        );
        if ($condition === NotificationConditionEvaluationResult::NotMatched) {
            return new NotificationRecipientSelection($capability, $event->purpose,
                (string) $event->context['reference'], [], $this->consumerReference);
        }
        if ($condition !== NotificationConditionEvaluationResult::Matched) {
            throw new InvalidArgumentException('Notification policy condition is indeterminate.');
        }

        return $this->selectors->resolve($request);
    }
}
