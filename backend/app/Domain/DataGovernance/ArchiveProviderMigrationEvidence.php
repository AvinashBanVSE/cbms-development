<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;

/** Resolved evidence from current provider, region, key, hold and continuity contracts. */
final readonly class ArchiveProviderMigrationEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public string $sourceManifestFingerprint,
        public int $expectedArchiveVersion,
        public int $expectedObjectVersion,
        public ObjectStorageReference $currentObjectReference,
        public ObjectStorageReference $destinationObjectReference,
        public ?bool $migrationAuthorityVerified,
        public ?bool $destinationProviderQualified,
        public ?bool $destinationRegionApproved,
        public ?bool $formatAndSchemaCompatible,
        public ?bool $encryptionAndKeyRecoverable,
        public ?bool $holdsAndRetentionPreserved,
        public ?bool $dependenciesAndManifestEquivalent,
        public ?bool $destinationRetrievalVerified,
        public ?bool $scopeAndLogicalAccountingReconciled,
        public ?bool $mandatoryAuditAvailable,
    ) {}

    public function passesFor(
        CanonicalIdentifier $operationId,
        ArchiveManifest $sourceManifest,
        int $expectedArchiveVersion,
        int $expectedObjectVersion,
        ObjectStorageReference $currentObjectReference,
        ObjectStorageReference $destinationObjectReference,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->archiveId->value === $sourceManifest->archiveId->value
            && hash_equals($this->sourceManifestFingerprint, $sourceManifest->fingerprint())
            && $this->expectedArchiveVersion === $expectedArchiveVersion
            && $this->expectedObjectVersion === $expectedObjectVersion
            && $this->currentObjectReference->key() === $currentObjectReference->key()
            && $this->destinationObjectReference->key() === $destinationObjectReference->key()
            && $this->passesContinuityGates();
    }

    private function passesContinuityGates(): bool
    {
        return $this->migrationAuthorityVerified === true
            && $this->destinationProviderQualified === true
            && $this->destinationRegionApproved === true
            && $this->formatAndSchemaCompatible === true
            && $this->encryptionAndKeyRecoverable === true
            && $this->holdsAndRetentionPreserved === true
            && $this->dependenciesAndManifestEquivalent === true
            && $this->destinationRetrievalVerified === true
            && $this->scopeAndLogicalAccountingReconciled === true
            && $this->mandatoryAuditAvailable === true;
    }
}
