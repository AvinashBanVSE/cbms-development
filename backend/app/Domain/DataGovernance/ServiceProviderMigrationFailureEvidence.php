<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Reconciled result evidence for one failed Service Provider cutover attempt. */
final readonly class ServiceProviderMigrationFailureEvidence
{
    public function __construct(
        public CanonicalIdentifier $attemptId,
        public CanonicalIdentifier $organizationId,
        public CanonicalIdentifier $sourceProviderId,
        public CanonicalIdentifier $destinationProviderId,
        public int $expectedRelationshipVersion,
        public int $actualRelationshipVersion,
        public CanonicalIdentifier $actualCurrentProviderId,
        public ?bool $outcomeDefinitive,
        public ?bool $outcomeReconciled,
        public ?bool $priorRelationshipPreserved,
        public ?bool $destinationRelationshipActivated,
        public string $failureEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}

    public function confirmsPriorStatePreserved(
        CanonicalIdentifier $attemptId,
        CanonicalIdentifier $organizationId,
        CanonicalIdentifier $sourceProviderId,
        CanonicalIdentifier $destinationProviderId,
        int $expectedRelationshipVersion,
    ): bool {
        return $this->attemptId->value === $attemptId->value
            && $this->organizationId->value === $organizationId->value
            && $this->sourceProviderId->value === $sourceProviderId->value
            && $this->destinationProviderId->value === $destinationProviderId->value
            && $this->expectedRelationshipVersion === $expectedRelationshipVersion
            && $this->actualRelationshipVersion === $expectedRelationshipVersion
            && $this->actualCurrentProviderId->value === $sourceProviderId->value
            && $this->outcomeDefinitive === true
            && $this->outcomeReconciled === true
            && $this->priorRelationshipPreserved === true
            && $this->destinationRelationshipActivated === false
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->failureEvidenceReference) === 1
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->mandatoryAuditEvidenceReference) === 1;
    }
}
