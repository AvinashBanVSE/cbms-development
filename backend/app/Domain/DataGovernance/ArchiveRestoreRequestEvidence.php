<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Current, independently resolved archive, authority, target and restriction evidence. */
final readonly class ArchiveRestoreRequestEvidence
{
    public function __construct(
        public ?bool $sourceArchiveQualified,
        public ?bool $restoreAuthorityCurrent,
        public ?bool $destinationContextAuthorized,
        public ?bool $modeSeparatelyApproved,
        public ?bool $dependenciesSupported,
        public ?bool $currentRestrictionsChecked,
        public ?bool $disposalAndErasureMarkersClear,
        public ?bool $targetConflictChecked,
        public ?bool $targetIdentityApproved,
        public ?bool $auditAvailable,
    ) {}

    public function passes(): bool
    {
        return $this->sourceArchiveQualified === true
            && $this->restoreAuthorityCurrent === true
            && $this->destinationContextAuthorized === true
            && $this->modeSeparatelyApproved === true
            && $this->dependenciesSupported === true
            && $this->currentRestrictionsChecked === true
            && $this->disposalAndErasureMarkersClear === true
            && $this->targetConflictChecked === true
            && $this->targetIdentityApproved === true
            && $this->auditAvailable === true;
    }
}
