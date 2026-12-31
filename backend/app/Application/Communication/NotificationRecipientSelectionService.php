<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

/** Executes a registered event consumer's occurrence-to-selector workflow. */
final readonly class NotificationRecipientSelectionService
{
    public function __construct(
        private NotificationEventOccurrenceReader $occurrences,
        private NotificationRecipientSelectorRegistry $selectors,
        private string $consumerReference,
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
}
