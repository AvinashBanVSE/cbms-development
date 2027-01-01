<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Fresh exact-target facts required before restored staging may be published. */
final readonly class ArchiveRestorePublicationEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public int $sourceArchiveVersion,
        public string $sourceManifestFingerprint,
        public string $sourceScope,
        public string $sourceContext,
        public DateTimeImmutable $sourceCutoff,
        public string $destinationContext,
        public ArchiveRestoreMode $mode,
        public string $purpose,
        public ?string $targetIdentity,
        public ?string $targetState,
        public ?int $targetVersion,
        public ?bool $currentRestoreAuthority,
        public ?bool $sourceQualificationCurrent,
        public ?bool $currentRestrictionsRechecked,
        public ?bool $preservationHoldsResolvedOrPreserved,
        public ?bool $disposalMarkersRechecked,
        public ?bool $targetConflictRechecked,
        public ?bool $schemaIdentityClassificationAndDependenciesVerified,
        public ?bool $stagingIsolationAndSideEffectSuppressionVerified,
        public ?bool $atomicPublicationBoundaryPrepared,
        public ?bool $auditAvailable,
        public string $evidenceReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}

    public function passesFor(ArchiveRestorePlan $request): bool
    {
        return $this->operationId->value === $request->operationId->value
            && $this->archiveId->value === $request->archiveId->value
            && $this->sourceArchiveVersion === $request->sourceArchiveVersion
            && hash_equals($this->sourceManifestFingerprint, $request->sourceManifestFingerprint)
            && $this->sourceScope === $request->sourceScope
            && $this->sourceContext === $request->sourceContext
            && $this->sourceCutoff == $request->sourceCutoff
            && $this->destinationContext === $request->destinationContext
            && $this->mode === $request->mode
            && $this->purpose === $request->purpose
            && $this->targetIdentity === $request->targetIdentity
            && $this->targetState === $request->expectedTargetState
            && $this->targetVersion === $request->expectedTargetVersion
            && $this->currentRestoreAuthority === true
            && $this->sourceQualificationCurrent === true
            && $this->currentRestrictionsRechecked === true
            && $this->preservationHoldsResolvedOrPreserved === true
            && $this->disposalMarkersRechecked === true
            && $this->targetConflictRechecked === true
            && $this->schemaIdentityClassificationAndDependenciesVerified === true
            && $this->stagingIsolationAndSideEffectSuppressionVerified === true
            && $this->atomicPublicationBoundaryPrepared === true
            && $this->auditAvailable === true
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->evidenceReference) === 1
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->mandatoryAuditEvidenceReference) === 1;
    }
}
