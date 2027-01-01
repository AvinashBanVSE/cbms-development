<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/**
 * Fails closed until the owning contracts establish complete migration
 * continuity. This planner cannot mutate provider relationships or ownership.
 * Requirements: SPI.R017, OIP.R018, BUI.R019, SUP.R041-R042, Master §§6.5,16.
 */
final class ServiceProviderMigrationLifecycle
{
    public static function plan(
        CanonicalIdentifier $operationId,
        CanonicalIdentifier $organizationId,
        CanonicalIdentifier $sourceProviderId,
        CanonicalIdentifier $destinationProviderId,
        int $expectedRelationshipVersion,
        ServiceProviderMigrationEvidence $evidence,
    ): ServiceProviderMigrationPlan {
        if ($sourceProviderId->value === $destinationProviderId->value
            || $expectedRelationshipVersion < 1 || $expectedRelationshipVersion === PHP_INT_MAX
            || ! $evidence->isReadyFor(
                $operationId,
                $organizationId,
                $sourceProviderId,
                $destinationProviderId,
                $expectedRelationshipVersion,
            )) {
            throw new InvalidArgumentException('Service Provider migration is not eligible.');
        }

        return new ServiceProviderMigrationPlan(
            $operationId,
            $organizationId,
            $sourceProviderId,
            $destinationProviderId,
            $expectedRelationshipVersion,
            $evidence->migrationContinuityEvidenceReference,
            $evidence->mandatoryAuditEvidenceReference,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
        );
    }
}
