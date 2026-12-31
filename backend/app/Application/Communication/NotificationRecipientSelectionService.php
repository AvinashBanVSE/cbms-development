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
    ) {}

    public function select(
        CanonicalIdentifier $occurrence,
        NotificationRecipientCapabilityContract $capability,
        ?string $subjectReference = null,
        ?string $assignmentReference = null,
        ?int $assignmentVersion = null,
        ?string $workflowReference = null,
        ?string $workflowStageReference = null,
        ?int $workflowStageVersion = null,
    ): NotificationRecipientSelection {
        $event = $this->occurrences->forRegisteredConsumer($occurrence, $this->consumerReference);
        $request = $event->recipientSelectionRequest(
            $capability,
            $subjectReference,
            $assignmentReference,
            $assignmentVersion,
            $workflowReference,
            $workflowStageReference,
            $workflowStageVersion,
        );

        return $this->selectors->resolve($request);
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
        if ($selection->policyId->value !== $policy->value
            || $event->definitionId->value !== $selection->configuration->eventDefinition->value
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
        );

        return $this->selectors->resolve($request);
    }
}
