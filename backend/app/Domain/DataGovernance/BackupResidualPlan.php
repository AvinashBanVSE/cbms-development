<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Truthful pending-residual record; no backup deletion or disposal completion occurs. */
final readonly class BackupResidualPlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $backupManifestFingerprint,
        public string $backupScopeReference,
        public DateTimeImmutable $backupCutoff,
        public string $suppressionMarkerEvidenceReference,
        public string $lawfulDeadlineEvidenceReference,
        public string $authorizedSanitizationPathEvidenceReference,
        public string $residualAuditEvidenceReference,
        public BackupResidualOutcome $outcome,
        public bool $normalAccessSuppressed,
        public bool $backupReusePrevented,
        public bool $backupResidualPending,
        public bool $awaitingExternalVerification,
        public bool $destructionPerformed,
        public bool $verifiedDisposedWithinDefinedScope,
        public bool $commonDisposalGovernanceRequired,
        public ?string $verifiedDisposalEvidenceReference = null,
        public ?string $verifiedDisposalOutcomeFingerprint = null,
        public ?DateTimeImmutable $verifiedDisposedAt = null,
    ) {}
}
