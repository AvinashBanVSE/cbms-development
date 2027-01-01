<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

/** Source extraction evidence independent from object upload and retrieval. */
final readonly class ArchiveManifestVerificationEvidence
{
    public function __construct(
        public ?bool $sourceInventoryComplete,
        public ?bool $encryptionAndKeyRecoverable,
        public ?bool $schemaCompatible,
        public ?bool $dependenciesResolved,
    ) {}

    public function passes(): bool
    {
        return $this->sourceInventoryComplete === true
            && $this->encryptionAndKeyRecoverable === true
            && $this->schemaCompatible === true
            && $this->dependenciesResolved === true;
    }
}
