<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/**
 * Verified facts supplied by the owning policy, preservation and dependency readers.
 * Null means that the current fact is missing, stale or unresolved.
 */
final readonly class RetentionEvaluationEvidence
{
    public function __construct(
        public string $contextReference,
        public string $recordTypeId,
        public ?bool $policyResolved,
        public ?bool $policyConflict,
        public ?PreservationHoldCoverage $holdCoverage,
        public ?bool $otherPreservationClear,
        public ?bool $reviewDue,
        public ?bool $retentionComplete,
        public ?bool $purposeEnded,
        public ?bool $dependenciesResolved,
    ) {}

    public function appliesTo(string $contextReference, string $recordTypeId): bool
    {
        return $this->contextReference === $contextReference
            && $this->recordTypeId === $recordTypeId;
    }
}
