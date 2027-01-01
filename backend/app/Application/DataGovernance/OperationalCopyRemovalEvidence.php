<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\OffboardingDownloadWindow;
use App\Domain\DataGovernance\OffboardingWindowOutcome;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;

/** Resolved disposal facts bound to one exact operational-copy removal request. */
final readonly class OperationalCopyRemovalEvidence
{
    /**
     * @param  array<string, bool|null>  $disposalEvidence
     * @param  list<string>  $revalidationEvidenceReferences
     */
    public function __construct(
        public CanonicalIdentifier $operationId,
        public ObjectStorageReference $targetReference,
        public ObjectStorageLogicalReference $targetLogicalReference,
        public ObjectStorageObjectKind $targetKind,
        public int $expectedTargetVersion,
        public CanonicalIdentifier $archiveId,
        public string $archiveFingerprint,
        public bool $closureRelated,
        public ?OffboardingWindowOutcome $offboardingWindow,
        public ?string $offboardingWindowFingerprint,
        public string $purposeCode,
        public ?string $policyCode,
        public string $mandatoryAuditEvidenceReference,
        public array $revalidationEvidenceReferences,
        public array $disposalEvidence,
    ) {}

    public function matches(
        CanonicalIdentifier $operationId,
        ObjectStorageReference $targetReference,
        ObjectStorageLogicalReference $targetLogicalReference,
        ObjectStorageObjectKind $targetKind,
        int $expectedTargetVersion,
        ArchiveManifest $archive,
        bool $closureRelated,
        ?OffboardingWindowOutcome $offboardingWindow,
        ?OffboardingDownloadWindow $offboardingDownloadWindow,
        RecordPurpose $purpose,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->targetReference->key() === $targetReference->key()
            && $this->targetLogicalReference->key() === $targetLogicalReference->key()
            && $this->targetKind === $targetKind
            && $this->expectedTargetVersion === $expectedTargetVersion
            && $this->archiveId->value === $archive->archiveId->value
            && hash_equals($this->archiveFingerprint, $archive->fingerprint())
            && $this->closureRelated === $closureRelated
            && $this->offboardingWindow === $offboardingWindow
            && $this->offboardingWindowFingerprint === $offboardingDownloadWindow?->fingerprint()
            && $this->purposeCode === $purpose->code
            && $this->policyCode === $purpose->policyCode
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->mandatoryAuditEvidenceReference) === 1
            && self::hasCanonicalRevalidationReferences($this->revalidationEvidenceReferences);
    }

    /** @param array<array-key, mixed> $references */
    private static function hasCanonicalRevalidationReferences(array $references): bool
    {
        if (! array_is_list($references) || $references === []) {
            return false;
        }

        foreach ($references as $reference) {
            if (! is_string($reference)
                || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                return false;
            }
        }

        $sorted = $references;
        sort($sorted, SORT_STRING);
        if ($sorted !== $references || count(array_unique($references)) !== count($references)) {
            return false;
        }

        return true;
    }
}
