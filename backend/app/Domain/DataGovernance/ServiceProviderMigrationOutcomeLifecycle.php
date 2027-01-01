<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Confirms only an exact, fully reconciled provider cutover outcome. */
final class ServiceProviderMigrationOutcomeLifecycle
{
    public static function confirmCutover(
        CanonicalIdentifier $operationId,
        CanonicalIdentifier $organizationId,
        CanonicalIdentifier $sourceProviderId,
        CanonicalIdentifier $destinationProviderId,
        int $expectedRelationshipVersion,
        ServiceProviderMigrationOutcomeEvidence $evidence,
    ): ServiceProviderMigrationOutcomePlan {
        if ($expectedRelationshipVersion < 1
            || ! $evidence->confirmsCutoverFor(
                $operationId,
                $organizationId,
                $sourceProviderId,
                $destinationProviderId,
                $expectedRelationshipVersion,
                $evidence->priorFailedAttemptId,
                $evidence->priorFailureEvidenceReference,
                $evidence->priorFailureAuditEvidenceReference,
            )) {
            throw new InvalidArgumentException('Service Provider migration outcome is not confirmed.');
        }

        return new ServiceProviderMigrationOutcomePlan(
            $operationId,
            $organizationId,
            $sourceProviderId,
            $destinationProviderId,
            $expectedRelationshipVersion,
            $evidence->migrationContinuityEvidenceReference,
            $evidence->actualRelationshipVersion,
            $evidence->outcomeEvidenceReference,
            $evidence->mandatoryAuditEvidenceReference,
            true,
            true,
            true,
            $evidence->priorFailedAttemptId,
            $evidence->priorFailureEvidenceReference,
            $evidence->priorFailureAuditEvidenceReference,
        );
    }
}
