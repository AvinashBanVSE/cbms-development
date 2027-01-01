<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Fail-closed preservation plan; it does not retry or change provider authority. */
final readonly class ServiceProviderMigrationFailureRecoveryPlan
{
    public function __construct(
        public CanonicalIdentifier $attemptId,
        public CanonicalIdentifier $organizationId,
        public CanonicalIdentifier $sourceProviderId,
        public CanonicalIdentifier $destinationProviderId,
        public int $expectedRelationshipVersion,
        public string $failureEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public bool $preservesPriorRelationship,
        public bool $keepsDestinationNonAuthoritative,
        public bool $requiresFreshAuthorityAndContinuityBeforeRetry,
        public bool $retryRequiresSeparateOperation,
    ) {}
}
