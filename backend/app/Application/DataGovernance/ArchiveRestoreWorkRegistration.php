<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ArchiveRestorePublicationPlan;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Registers an admitted archive restore as common Pending work; no restore executes here. */
final class ArchiveRestoreWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        ArchiveRestorePublicationPlan $plan,
        GovernanceWorkScope $targetScope,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        if ($targetScope->key() !== $plan->destinationContext
            || ! $plan->requiresSeparatePublicationAuthority
            || ! $plan->requiresAtomicPublication) {
            throw new InvalidArgumentException('Archive restore work registration is unavailable.');
        }

        $sourceScope = new GovernanceWorkScope('archive', $plan->archiveId->value);

        return new ControlledGovernanceWork(
            $workId,
            $plan->operationId,
            GovernanceWorkKind::RetrievalOrRestore,
            $sourceScope,
            $targetScope,
            self::selectionFingerprint($plan, $targetScope),
            $authorityEvidenceReference,
            [
                'archive:'.$plan->archiveId->value,
                'manifest:'.$plan->sourceManifestFingerprint,
                'publication_evidence:'.$plan->evidenceReference,
                $plan->mandatoryAuditEvidenceReference,
                'source_scope:'.$plan->sourceScope,
                'source_context:'.$plan->sourceContext,
            ],
            $plan->sourceCutoff,
            null,
            null,
        );
    }

    public static function selectionFingerprint(
        ArchiveRestorePublicationPlan $plan,
        GovernanceWorkScope $targetScope,
    ): string {
        $sourceScope = new GovernanceWorkScope('archive', $plan->archiveId->value);

        return hash('sha256', json_encode([
            $plan->operationId->value,
            $plan->archiveId->value,
            $plan->sourceArchiveVersion,
            $plan->sourceManifestFingerprint,
            $plan->sourceScope,
            $plan->sourceContext,
            $plan->sourceCutoff->format('Y-m-d\TH:i:s.uP'),
            $sourceScope->key(),
            $targetScope->key(),
            $plan->purpose,
            $plan->targetIdentity,
            $plan->targetState,
            $plan->targetVersion,
            $plan->evidenceReference,
            $plan->mandatoryAuditEvidenceReference,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
