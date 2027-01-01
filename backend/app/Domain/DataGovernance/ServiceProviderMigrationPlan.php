<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Prepared boundary for one provider relationship cutover; it performs no writes. */
final readonly class ServiceProviderMigrationPlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $organizationId,
        public CanonicalIdentifier $sourceProviderId,
        public CanonicalIdentifier $destinationProviderId,
        public int $expectedRelationshipVersion,
        public string $migrationContinuityEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public bool $preservesBusinessIdentityOwnershipAndStructure,
        public bool $requiresAtomicRelationshipCutover,
        public bool $requiresFormerProviderAccessFence,
        public bool $requiresPriorStatePreservationOnFailedCutover,
        public bool $requiresOutcomeReconciliationBeforeRetry,
        public bool $preservesSupportTicketIdentityConversationAndSlaHistory,
        public bool $requiresEligibleSupportTicketHandover,
        public bool $requiresSupportRelationshipGenerationFencing,
        public bool $requiresPendingSupportWorkRevalidation,
        public bool $excludesRestrictedSupportDataFromHandover,
        public ?CanonicalIdentifier $priorFailedAttemptId = null,
        public ?string $priorFailureEvidenceReference = null,
        public ?string $priorFailureAuditEvidenceReference = null,
    ) {}
}
