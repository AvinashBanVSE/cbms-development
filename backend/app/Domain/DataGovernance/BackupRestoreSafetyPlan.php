<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Backup recovery can enter isolated staging only; no live publication is authorized. */
final readonly class BackupRestoreSafetyPlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $manifestFingerprint,
        public string $reconciliationEvidenceReference,
        public DateTimeImmutable $sourceCutoff,
        public string $sourceScopeReference,
        public string $destinationContext,
        public int $expectedTargetVersion,
        public bool $restrictedStagingRequired,
        public bool $externalEffectsInhibited,
        public bool $replaySuppressionRequired,
        public bool $publicationAuthorityRequiredSeparately,
        public bool $requiresCurrentRestrictionAndHoldRevalidation,
        public bool $requiresIndependentRevocationAndDisposalFenceReconciliation,
        public bool $requiresDisposalMarkersAndBackupResidualReconciliation,
        public bool $requiresCredentialAndSetupProofReconciliation,
    ) {}
}
