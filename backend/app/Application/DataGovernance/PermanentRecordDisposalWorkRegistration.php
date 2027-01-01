<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Shared\Identity\CanonicalIdentifier;

/** Freezes an eligible exact selection as Pending work; it grants no delete execution. */
final class PermanentRecordDisposalWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        PermanentRecordDisposalPlan $plan,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        return new ControlledGovernanceWork(
            $workId,
            $plan->operationId,
            GovernanceWorkKind::PermanentDisposal,
            $plan->scope,
            null,
            $plan->selectionFingerprint(),
            $authorityEvidenceReference,
            [
                'record_purpose:'.$plan->recordPurposeCode,
                'retention_policy:'.$plan->policyCode,
                'target:'.$plan->targetReference,
                'target_version:'.$plan->expectedTargetVersion,
                'reason:'.$plan->reasonReference,
                'copy_inventory:'.$plan->copyInventoryFingerprint,
                'estimated_records:'.$plan->estimatedRecordCount,
                'estimated_bytes:'.$plan->estimatedBytes,
                'disposal_evidence:'.$plan->disposalEvidenceFingerprint,
                $plan->mandatoryAuditEvidenceReference,
                ...array_map(static fn (string $reference): string => 'copy:'.$reference, $plan->copyInventoryReferences),
                ...array_map(static fn (string $reference): string => 'dependency:'.$reference, $plan->dependencyReferences),
                ...$plan->currentPolicyVersionReferences,
                ...$plan->revalidationEvidenceReferences,
            ],
            $plan->sourceCutoff,
            null,
            null,
        );
    }
}
