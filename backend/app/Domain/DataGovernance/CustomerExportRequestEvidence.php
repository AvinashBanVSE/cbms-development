<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Fresh scope, disclosure and extraction facts bound to one exact request selection. */
final readonly class CustomerExportRequestEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public string $authorizedContext,
        public string $scopeReference,
        public string $schemaVersion,
        public string $selectionFingerprint,
        public ?bool $requestAuthorityCurrent,
        public ?bool $scopeAndRecipientAuthorized,
        public ?bool $classificationAndDisclosureReviewed,
        public ?bool $selectedTypesRegistered,
        public ?bool $dependencyInventoryComplete,
        public ?bool $retentionAndLegalRestrictionsChecked,
        public ?bool $consistentCutoffAvailable,
        public ?bool $sizeAndProcessingReviewComplete,
        public ?bool $auditAvailable,
        public ?string $authorityEvidenceReference,
        public ?string $auditEvidenceReference,
    ) {}

    public function passesFor(
        CanonicalIdentifier $operationId,
        string $authorizedContext,
        string $scopeReference,
        string $schemaVersion,
        string $selectionFingerprint,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->authorizedContext === $authorizedContext
            && $this->scopeReference === $scopeReference
            && $this->schemaVersion === $schemaVersion
            && hash_equals($this->selectionFingerprint, $selectionFingerprint)
            && $this->requestAuthorityCurrent === true
            && $this->scopeAndRecipientAuthorized === true
            && $this->classificationAndDisclosureReviewed === true
            && $this->selectedTypesRegistered === true
            && $this->dependencyInventoryComplete === true
            && $this->retentionAndLegalRestrictionsChecked === true
            && $this->consistentCutoffAvailable === true
            && $this->sizeAndProcessingReviewComplete === true
            && $this->auditAvailable === true
            && $this->authorityEvidenceReference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $this->authorityEvidenceReference) === 1
            && $this->auditEvidenceReference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->auditEvidenceReference) === 1;
    }
}
