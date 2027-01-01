<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Confirmed outcome record; it performs no relationship write or access operation. */
final readonly class ServiceProviderMigrationOutcomePlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $organizationId,
        public CanonicalIdentifier $sourceProviderId,
        public CanonicalIdentifier $destinationProviderId,
        public int $expectedRelationshipVersion,
        public string $migrationContinuityEvidenceReference,
        public int $actualRelationshipVersion,
        public string $outcomeEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public bool $destinationIsCurrentProvider,
        public bool $formerProviderAccessIsFenced,
        public bool $continuityEvidenceIsComplete,
        public ?CanonicalIdentifier $priorFailedAttemptId = null,
        public ?string $priorFailureEvidenceReference = null,
        public ?string $priorFailureAuditEvidenceReference = null,
    ) {}
}
