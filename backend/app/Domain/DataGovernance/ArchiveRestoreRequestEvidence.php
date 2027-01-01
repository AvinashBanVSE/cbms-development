<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Current, independently resolved archive, authority, target, preservation-hold and restriction evidence. */
final readonly class ArchiveRestoreRequestEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public int $sourceArchiveVersion,
        public string $sourceManifestFingerprint,
        public string $destinationContext,
        public ArchiveRestoreMode $mode,
        public string $purpose,
        public ?string $targetIdentity,
        public ?string $expectedTargetState,
        public ?int $expectedTargetVersion,
        public ?bool $sourceArchiveQualified,
        public ?bool $restoreAuthorityCurrent,
        public ?bool $destinationContextAuthorized,
        public ?bool $modeSeparatelyApproved,
        public ?bool $dependenciesSupported,
        public ?bool $currentRestrictionsChecked,
        public ?bool $preservationHoldsResolvedOrPreserved,
        public ?bool $disposalAndErasureMarkersClear,
        public ?bool $targetConflictChecked,
        public ?bool $targetIdentityApproved,
        public ?bool $auditAvailable,
    ) {}

    public function passesFor(
        CanonicalIdentifier $operationId,
        ArchiveManifest $source,
        int $sourceArchiveVersion,
        string $destinationContext,
        ArchiveRestoreMode $mode,
        string $purpose,
        ?string $targetIdentity,
        ?string $expectedTargetState,
        ?int $expectedTargetVersion,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->archiveId->value === $source->archiveId->value
            && $this->sourceArchiveVersion === $sourceArchiveVersion
            && hash_equals($this->sourceManifestFingerprint, $source->fingerprint())
            && $this->destinationContext === $destinationContext
            && $this->mode === $mode
            && $this->purpose === $purpose
            && $this->targetIdentity === $targetIdentity
            && $this->expectedTargetState === $expectedTargetState
            && $this->expectedTargetVersion === $expectedTargetVersion
            && $this->sourceArchiveQualified === true
            && $this->restoreAuthorityCurrent === true
            && $this->destinationContextAuthorized === true
            && $this->modeSeparatelyApproved === true
            && $this->dependenciesSupported === true
            && $this->currentRestrictionsChecked === true
            && $this->preservationHoldsResolvedOrPreserved === true
            && $this->disposalAndErasureMarkersClear === true
            && $this->targetConflictChecked === true
            && $this->targetIdentityApproved === true
            && $this->auditAvailable === true;
    }
}
