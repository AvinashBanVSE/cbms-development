<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Actual result observations for one authorized Service Provider migration operation. */
final readonly class ServiceProviderMigrationOutcomeEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $organizationId,
        public CanonicalIdentifier $sourceProviderId,
        public CanonicalIdentifier $destinationProviderId,
        public int $expectedRelationshipVersion,
        public string $migrationContinuityEvidenceReference,
        public int $actualRelationshipVersion,
        public CanonicalIdentifier $actualCurrentProviderId,
        public ?bool $cutoverCommitted,
        public ?bool $formerProviderAccessFenced,
        public ?bool $ownershipAndTenantRightsPreserved,
        public ?bool $supportIdentityConversationAndSlaPreserved,
        public ?bool $providerResponsibilityIntervalsPreserved,
        public ?bool $pendingSupportWorkRevalidated,
        public ?bool $commercialAndFinancialProvenancePreserved,
        public ?bool $auditAvailable,
        public string $outcomeEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public ?CanonicalIdentifier $priorFailedAttemptId = null,
        public ?string $priorFailureEvidenceReference = null,
        public ?string $priorFailureAuditEvidenceReference = null,
    ) {}

    public function confirmsCutoverFor(
        CanonicalIdentifier $operationId,
        CanonicalIdentifier $organizationId,
        CanonicalIdentifier $sourceProviderId,
        CanonicalIdentifier $destinationProviderId,
        int $expectedRelationshipVersion,
        ?CanonicalIdentifier $priorFailedAttemptId = null,
        ?string $priorFailureEvidenceReference = null,
        ?string $priorFailureAuditEvidenceReference = null,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->organizationId->value === $organizationId->value
            && $this->sourceProviderId->value === $sourceProviderId->value
            && $this->destinationProviderId->value === $destinationProviderId->value
            && $sourceProviderId->value !== $destinationProviderId->value
            && self::isSafeRequiredReference($this->migrationContinuityEvidenceReference)
            && $this->expectedRelationshipVersion === $expectedRelationshipVersion
            && $this->actualRelationshipVersion === $expectedRelationshipVersion + 1
            && $this->actualCurrentProviderId->value === $destinationProviderId->value
            && $this->cutoverCommitted === true
            && $this->formerProviderAccessFenced === true
            && $this->ownershipAndTenantRightsPreserved === true
            && $this->supportIdentityConversationAndSlaPreserved === true
            && $this->providerResponsibilityIntervalsPreserved === true
            && $this->pendingSupportWorkRevalidated === true
            && $this->commercialAndFinancialProvenancePreserved === true
            && $this->auditAvailable === true
            && self::isSafeRequiredReference($this->outcomeEvidenceReference)
            && self::isSafeRequiredReference($this->mandatoryAuditEvidenceReference)
            && $this->priorFailedAttemptId?->value === $priorFailedAttemptId?->value
            && $this->priorFailureEvidenceReference === $priorFailureEvidenceReference
            && $this->priorFailureAuditEvidenceReference === $priorFailureAuditEvidenceReference
            && (($this->priorFailedAttemptId === null && $this->priorFailureEvidenceReference === null && $this->priorFailureAuditEvidenceReference === null)
                || ($this->priorFailedAttemptId !== null
                    && $this->priorFailureEvidenceReference !== null
                    && $this->priorFailureAuditEvidenceReference !== null
                    && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->priorFailureEvidenceReference) === 1
                    && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->priorFailureAuditEvidenceReference) === 1));
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
