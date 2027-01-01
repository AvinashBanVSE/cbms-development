<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ServiceProviderMigrationOutcomeEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationOutcomePlan;
use App\Domain\DataGovernance\ServiceProviderMigrationPlan;
use InvalidArgumentException;

/** Binds confirmed provider cutover evidence to its exact eligible migration plan. */
final class ServiceProviderMigrationOutcomeBinding
{
    public static function assertMatches(
        ServiceProviderMigrationPlan $migration,
        ServiceProviderMigrationOutcomePlan $outcome,
        ServiceProviderMigrationOutcomeEvidence $evidence,
    ): void {
        if ($migration->sourceProviderId->value === $migration->destinationProviderId->value
            || $migration->expectedRelationshipVersion < 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $migration->migrationContinuityEvidenceReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $migration->mandatoryAuditEvidenceReference) !== 1
            || $migration->operationId->value !== $outcome->operationId->value
            || $migration->organizationId->value !== $outcome->organizationId->value
            || $migration->sourceProviderId->value !== $outcome->sourceProviderId->value
            || $migration->destinationProviderId->value !== $outcome->destinationProviderId->value
            || $migration->expectedRelationshipVersion !== $outcome->expectedRelationshipVersion
            || ! hash_equals($migration->migrationContinuityEvidenceReference, $outcome->migrationContinuityEvidenceReference)
            || ! hash_equals($outcome->migrationContinuityEvidenceReference, $evidence->migrationContinuityEvidenceReference)
            || $outcome->actualRelationshipVersion !== $evidence->actualRelationshipVersion
            || ! hash_equals($outcome->outcomeEvidenceReference, $evidence->outcomeEvidenceReference)
            || ! hash_equals($outcome->mandatoryAuditEvidenceReference, $evidence->mandatoryAuditEvidenceReference)
            || $migration->priorFailedAttemptId?->value !== $outcome->priorFailedAttemptId?->value
            || $migration->priorFailureEvidenceReference !== $outcome->priorFailureEvidenceReference
            || $migration->priorFailureAuditEvidenceReference !== $outcome->priorFailureAuditEvidenceReference
            || ! $outcome->destinationIsCurrentProvider
            || ! $outcome->formerProviderAccessIsFenced
            || ! $outcome->continuityEvidenceIsComplete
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
            || ! $evidence->confirmsCutoverFor(
                $migration->operationId,
                $migration->organizationId,
                $migration->sourceProviderId,
                $migration->destinationProviderId,
                $migration->expectedRelationshipVersion,
                $migration->priorFailedAttemptId,
                $migration->priorFailureEvidenceReference,
                $migration->priorFailureAuditEvidenceReference,
            )) {
            throw new InvalidArgumentException('Service Provider migration outcome does not match its eligible plan.');
        }
    }
}
