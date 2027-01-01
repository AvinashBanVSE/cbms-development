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
            || preg_match('/^[a-f0-9]{64}$/D', $plan->verifiedArchiveFingerprint) !== 1
            || preg_match('/^[a-z][a-z0-9_]*(?:\\.[a-z][a-z0-9_]*)+$/D', $plan->recordPurposeCode) !== 1
            || ($plan->retentionPolicyCode !== null
                && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $plan->retentionPolicyCode) !== 1)
            || preg_match('/^[a-f0-9]{64}$/D', $plan->disposalEvidenceFingerprint) !== 1
            || ($plan->closureRelated && preg_match('/^[a-f0-9]{64}$/D', $plan->offboardingWindowFingerprint ?? '') !== 1)
            || (! $plan->closureRelated && $plan->offboardingWindowFingerprint !== null)) {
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
        $versionReferences = [
            'archive:'.$plan->verifiedArchiveId->value,
            'archive_manifest:'.$plan->verifiedArchiveFingerprint,
            'record_purpose:'.$plan->recordPurposeCode,
            'disposal_evidence:'.$plan->disposalEvidenceFingerprint,
            $plan->mandatoryAuditEvidenceReference,
            ...$plan->revalidationEvidenceReferences,
            'logical_record:'.$plan->targetLogicalReference->key(),
            'storage_object:'.$plan->targetReference->key(),
            'storage_object_version:'.$plan->expectedTargetVersion,
            'object_kind:'.$plan->targetKind->value,
        ];
        if ($plan->retentionPolicyCode !== null) {
            $versionReferences[] = 'retention_policy:'.$plan->retentionPolicyCode;
        }
        if ($plan->offboardingWindowFingerprint !== null) {
            $versionReferences[] = 'offboarding_window:'.$plan->offboardingWindowFingerprint;
        }

        return new ControlledGovernanceWork(
            $workId,
            $plan->operationId,
            GovernanceWorkKind::OperationalCopyRemoval,
            $sourceScope,
            $targetScope,
            self::selectionFingerprint($plan, $sourceScope, $targetScope),
            $authorityEvidenceReference,
            $versionReferences,
            $plan->sourceCutoff,
            null,
            null,
        );
    }

    public static function selectionFingerprint(
        OperationalCopyRemovalPlan $plan,
        GovernanceWorkScope $sourceScope,
        GovernanceWorkScope $targetScope,
    ): string {
        return hash('sha256', json_encode([
            $plan->operationId->value,
            $plan->targetReference->key(),
            $plan->targetLogicalReference->key(),
            $plan->targetKind->value,
            $plan->expectedTargetVersion,
            $plan->verifiedArchiveId->value,
            $plan->verifiedArchiveFingerprint,
            $plan->recordPurposeCode,
            $plan->retentionPolicyCode,
            $plan->disposalEvidenceFingerprint,
            $plan->mandatoryAuditEvidenceReference,
            $plan->revalidationEvidenceReferences,
            $plan->sourceCutoff->format('Y-m-d\\TH:i:s.uP'),
            $plan->closureRelated,
            $plan->offboardingWindowFingerprint,
            $sourceScope->key(),
            $targetScope->key(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
