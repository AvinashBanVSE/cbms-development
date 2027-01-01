<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Group 10B migration failure boundary: preserve prior authority and reconcile before retry. */
final class ServiceProviderMigrationFailureLifecycle
{
    public static function preservePriorState(
        CanonicalIdentifier $attemptId,
        CanonicalIdentifier $organizationId,
        CanonicalIdentifier $sourceProviderId,
        CanonicalIdentifier $destinationProviderId,
        int $expectedRelationshipVersion,
        ServiceProviderMigrationFailureEvidence $evidence,
    ): ServiceProviderMigrationFailureRecoveryPlan {
        if ($sourceProviderId->value === $destinationProviderId->value
            || $expectedRelationshipVersion < 1
            || ! $evidence->confirmsPriorStatePreserved(
                $attemptId,
                $organizationId,
                $sourceProviderId,
                $destinationProviderId,
                $expectedRelationshipVersion,
            )) {
            throw new InvalidArgumentException('Service Provider migration failure is not reconciled.');
        }

        return new ServiceProviderMigrationFailureRecoveryPlan(
            $attemptId,
            $organizationId,
            $sourceProviderId,
            $destinationProviderId,
            $expectedRelationshipVersion,
            $evidence->failureEvidenceReference,
            $evidence->mandatoryAuditEvidenceReference,
            true,
            true,
            true,
            true,
        );
    }
}
