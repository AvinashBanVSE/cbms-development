<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Registers one eligible copy removal as common Pending work; it performs no deletion. */
final class OperationalCopyRemovalWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        OperationalCopyRemovalPlan $plan,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        if ($plan->expectedTargetVersion < 1
            || preg_match('/^[a-f0-9]{64}$/D', $plan->verifiedArchiveFingerprint) !== 1) {
            throw new InvalidArgumentException('Operational copy removal work registration is unavailable.');
        }

        $sourceScope = new GovernanceWorkScope(
            $plan->targetLogicalReference->scope,
            $plan->targetLogicalReference->stableId,
        );
        $targetScope = new GovernanceWorkScope(
            $plan->targetReference->scope,
            $plan->targetReference->stableId,
        );
        $selectionFingerprint = hash('sha256', json_encode([
            $plan->operationId->value,
            $plan->targetReference->key(),
            $plan->targetLogicalReference->key(),
            $plan->targetKind->value,
            $plan->expectedTargetVersion,
            $plan->verifiedArchiveId->value,
            $plan->verifiedArchiveFingerprint,
            $plan->sourceCutoff->format('Y-m-d\\TH:i:s.uP'),
            $plan->closureRelated,
            $sourceScope->key(),
            $targetScope->key(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return new ControlledGovernanceWork(
            $workId,
            $plan->operationId,
            GovernanceWorkKind::OperationalCopyRemoval,
            $sourceScope,
            $targetScope,
            $selectionFingerprint,
            $authorityEvidenceReference,
            [
                'archive:'.$plan->verifiedArchiveId->value,
                'archive_manifest:'.$plan->verifiedArchiveFingerprint,
                'logical_record:'.$plan->targetLogicalReference->key(),
                'storage_object:'.$plan->targetReference->key(),
                'storage_object_version:'.$plan->expectedTargetVersion,
                'object_kind:'.$plan->targetKind->value,
            ],
            $plan->sourceCutoff,
            null,
            null,
        );
    }
}
