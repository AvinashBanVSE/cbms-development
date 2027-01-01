<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Composes the shared fail-closed gates into one exact record-level disposal snapshot. */
final class PermanentRecordDisposalEligibility
{
    /**
     * @param  array<string, bool|null>  $disposalEvidence
     * @param  list<string>  $currentPolicyVersionReferences
     * @param  list<string>  $revalidationEvidenceReferences
     * @param  list<string>  $copyInventoryReferences
     * @param  list<string>  $dependencyReferences
     */
    public static function prepare(
        CanonicalIdentifier $operationId,
        GovernanceWorkScope $scope,
        string $targetReference,
        int $expectedTargetVersion,
        RecordPurpose $purpose,
        string $reasonReference,
        DateTimeImmutable $sourceCutoff,
        array $copyInventoryReferences,
        array $dependencyReferences,
        int $estimatedRecordCount,
        int $estimatedBytes,
        array $currentPolicyVersionReferences,
        array $revalidationEvidenceReferences,
        string $mandatoryAuditEvidenceReference,
        DateTimeImmutable $evaluatedAt,
        array $disposalEvidence,
    ): PermanentRecordDisposalPlan {
        return PermanentRecordDisposalPlan::prepare(
            $operationId,
            $scope,
            $targetReference,
            $expectedTargetVersion,
            $purpose,
            $reasonReference,
            $sourceCutoff,
            $copyInventoryReferences,
            $dependencyReferences,
            $estimatedRecordCount,
            $estimatedBytes,
            $currentPolicyVersionReferences,
            $revalidationEvidenceReferences,
            $mandatoryAuditEvidenceReference,
            $evaluatedAt,
            $disposalEvidence,
        );
    }
}
