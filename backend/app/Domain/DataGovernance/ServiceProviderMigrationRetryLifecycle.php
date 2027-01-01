<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Prepares a distinct retry only from preserved prior state and fresh continuity evidence. */
final class ServiceProviderMigrationRetryLifecycle
{
    public static function planRetry(
        CanonicalIdentifier $retryOperationId,
        ServiceProviderMigrationFailureRecoveryPlan $failurePlan,
        ServiceProviderMigrationEvidence $freshEvidence,
    ): ServiceProviderMigrationPlan {
        if ($retryOperationId->value === $failurePlan->attemptId->value
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $failurePlan->failureEvidenceReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $failurePlan->mandatoryAuditEvidenceReference) !== 1
            || ! $failurePlan->preservesPriorRelationship
            || ! $failurePlan->keepsDestinationNonAuthoritative
            || ! $failurePlan->requiresFreshAuthorityAndContinuityBeforeRetry
            || ! $failurePlan->retryRequiresSeparateOperation) {
            throw new InvalidArgumentException('Service Provider migration retry is not eligible.');
        }

        $plan = ServiceProviderMigrationLifecycle::plan(
            $retryOperationId,
            $failurePlan->organizationId,
            $failurePlan->sourceProviderId,
            $failurePlan->destinationProviderId,
            $failurePlan->expectedRelationshipVersion,
            $freshEvidence,
        );

        return new ServiceProviderMigrationPlan(
            $plan->operationId,
            $plan->organizationId,
            $plan->sourceProviderId,
            $plan->destinationProviderId,
            $plan->expectedRelationshipVersion,
            $plan->migrationContinuityEvidenceReference,
            $plan->mandatoryAuditEvidenceReference,
            $plan->preservesBusinessIdentityOwnershipAndStructure,
            $plan->requiresAtomicRelationshipCutover,
            $plan->requiresFormerProviderAccessFence,
            $plan->requiresPriorStatePreservationOnFailedCutover,
            $plan->requiresOutcomeReconciliationBeforeRetry,
            $plan->preservesSupportTicketIdentityConversationAndSlaHistory,
            $plan->requiresEligibleSupportTicketHandover,
            $plan->requiresSupportRelationshipGenerationFencing,
            $plan->requiresPendingSupportWorkRevalidation,
            $plan->excludesRestrictedSupportDataFromHandover,
            $failurePlan->attemptId,
            $failurePlan->failureEvidenceReference,
            $failurePlan->mandatoryAuditEvidenceReference,
        );
    }
}
