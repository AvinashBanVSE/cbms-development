<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ServiceProviderMigrationFailureEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationFailureRecoveryPlan;
use App\Domain\DataGovernance\ServiceProviderMigrationPlan;
use InvalidArgumentException;

/** Binds reconciled failure evidence to its exact provider migration attempt. */
final class ServiceProviderMigrationFailureBinding
{
    public static function assertMatches(
        ServiceProviderMigrationPlan $migration,
        ServiceProviderMigrationFailureRecoveryPlan $failure,
        ServiceProviderMigrationFailureEvidence $evidence,
    ): void {
        if ($migration->sourceProviderId->value === $migration->destinationProviderId->value
            || $migration->expectedRelationshipVersion < 1
            || $migration->operationId->value !== $failure->attemptId->value
            || $migration->organizationId->value !== $failure->organizationId->value
            || $migration->sourceProviderId->value !== $failure->sourceProviderId->value
            || $migration->destinationProviderId->value !== $failure->destinationProviderId->value
            || $migration->expectedRelationshipVersion !== $failure->expectedRelationshipVersion
            || ! hash_equals($failure->failureEvidenceReference, $evidence->failureEvidenceReference)
            || ! hash_equals($failure->mandatoryAuditEvidenceReference, $evidence->mandatoryAuditEvidenceReference)
            || ! $failure->preservesPriorRelationship
            || ! $failure->keepsDestinationNonAuthoritative
            || ! $failure->requiresFreshAuthorityAndContinuityBeforeRetry
            || ! $failure->retryRequiresSeparateOperation
            || ! $migration->preservesBusinessIdentityOwnershipAndStructure
            || ! $migration->requiresAtomicRelationshipCutover
            || ! $migration->requiresFormerProviderAccessFence
            || ! $migration->requiresPriorStatePreservationOnFailedCutover
            || ! $migration->requiresOutcomeReconciliationBeforeRetry
            || ! $migration->preservesSupportTicketIdentityConversationAndSlaHistory
            || ! $migration->requiresEligibleSupportTicketHandover
            || ! $migration->requiresSupportRelationshipGenerationFencing
            || ! $migration->requiresPendingSupportWorkRevalidation
            || ! $migration->excludesRestrictedSupportDataFromHandover
            || ! $evidence->confirmsPriorStatePreserved(
                $migration->operationId,
                $migration->organizationId,
                $migration->sourceProviderId,
                $migration->destinationProviderId,
                $migration->expectedRelationshipVersion,
            )) {
            throw new InvalidArgumentException('Service Provider migration failure does not match its eligible plan.');
        }
    }
}
