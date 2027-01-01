<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Actual failure and continuity facts for a backup or verification attempt. */
final readonly class BackupRecoveryFailureEvidence
{
    public function __construct(
        public ?bool $attemptOutcomeDefinitivelyFailed,
        public ?bool $priorCoverageStillRecoverable,
        public ?bool $coverageGapRecorded,
        public ?bool $authorizedOperationsAlertAvailable,
        public ?bool $failureAuditAvailable,
    ) {}

    public function passes(): bool
    {
        return $this->attemptOutcomeDefinitivelyFailed === true
            && $this->priorCoverageStillRecoverable === true
            && $this->coverageGapRecorded === true
            && $this->authorizedOperationsAlertAvailable === true
            && $this->failureAuditAvailable === true;
    }
}
