<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Revision-bound impact evidence that must be confirmed before catalogue archival. */
final readonly class CommercialCatalogueArchivalReview
{
    /**
     * @param  list<array{version:int,state:string,revision:int,definition_fingerprint:string}>  $versions
     * @param  list<string>  $affectedCatalogueReferences
     * @param  list<array<string,mixed>>  $dependentCatalogueVersions
     * @param  list<array<string,mixed>>  $acceptedCommercialRecords
     */
    public function __construct(
        public CanonicalIdentifier $catalogue,
        public int $revision,
        public string $recordType,
        public string $stableReference,
        public string $state,
        public array $affectedCatalogueReferences,
        public array $versions,
        public array $dependentCatalogueVersions,
        public array $acceptedCommercialRecords,
        public string $fingerprint,
    ) {
        if ($revision < 1 || $recordType === '' || $stableReference === '' || $state === ''
            || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1) {
            throw new InvalidArgumentException('Commercial catalogue archival review is unavailable.');
        }
    }

    public function matches(self $current): bool
    {
        return $this->catalogue->value === $current->catalogue->value
            && $this->revision === $current->revision
            && $this->recordType === $current->recordType
            && $this->stableReference === $current->stableReference
            && $this->state === $current->state
            && $this->affectedCatalogueReferences === $current->affectedCatalogueReferences
            && $this->versions === $current->versions
            && $this->dependentCatalogueVersions === $current->dependentCatalogueVersions
            && $this->acceptedCommercialRecords === $current->acceptedCommercialRecords
            && hash_equals($this->fingerprint, $current->fingerprint);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'catalogue_id' => $this->catalogue->value,
            'revision' => $this->revision,
            'record_type' => $this->recordType,
            'stable_reference' => $this->stableReference,
            'state' => $this->state,
            'affected_catalogue_references' => $this->affectedCatalogueReferences,
            'versions' => $this->versions,
            'dependent_catalogue_versions' => $this->dependentCatalogueVersions,
            'accepted_commercial_records' => $this->acceptedCommercialRecords,
            'fingerprint' => $this->fingerprint,
        ];
    }
}
