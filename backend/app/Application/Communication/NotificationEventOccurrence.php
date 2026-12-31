<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;

/** Historical immutable event facts loaded from the occurrence and its exact definition revision. */
final readonly class NotificationEventOccurrence
{
    /** @param array<string,mixed> $context @param array<string,mixed> $payload */
    public function __construct(
        public CanonicalIdentifier $id,
        public CanonicalIdentifier $definitionId,
        public int $definitionRevision,
        public string $code,
        public string $source,
        public string $producer,
        public string $purpose,
        public NotificationEventDefinitionContract $definition,
        public array $context,
        public array $payload,
        public CarbonImmutable $occurredAt,
        public string $outcome,
        public ?string $relatedRecordReference,
        public ?string $actorReference,
        public ?string $subjectReference = null,
        public ?string $assignmentReference = null,
        public ?int $assignmentVersion = null,
        public ?string $workflowReference = null,
        public ?string $workflowStageReference = null,
        public ?int $workflowStageVersion = null,
    ) {}

    public function recipientSelectionRequest(
        NotificationRecipientCapabilityContract $capability,
        ?string $subjectReference = null,
        ?string $assignmentReference = null,
        ?int $assignmentVersion = null,
        ?string $workflowReference = null,
        ?string $workflowStageReference = null,
        ?int $workflowStageVersion = null,
        ?string $consumerReference = null,
    ): NotificationRecipientSelectionRequest {
        $subjectReference ??= $this->subjectReference;
        $assignmentReference ??= $this->assignmentReference;
        $assignmentVersion ??= $this->assignmentVersion;
        $workflowReference ??= $this->workflowReference;
        $workflowStageReference ??= $this->workflowStageReference;
        $workflowStageVersion ??= $this->workflowStageVersion;

        return new NotificationRecipientSelectionRequest(
            $this->definition,
            $capability,
            $this->purpose,
            $this->context,
            $this->payload,
            $this->actorReference,
            $subjectReference,
            $this->relatedRecordReference,
            $assignmentReference,
            $assignmentVersion,
            $workflowReference,
            $workflowStageReference,
            $workflowStageVersion,
            $this->occurredAt,
            $consumerReference,
        );
    }
}
