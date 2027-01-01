<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRestoreSafetyPlan;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Registers a backup restore with the common Pending work contract; no execution occurs. */
final class BackupRestoreWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        BackupRestoreSafetyPlan $plan,
        GovernanceWorkScope $sourceScope,
        GovernanceWorkScope $targetScope,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        if ($sourceScope->key() !== $plan->sourceScopeReference
            || $targetScope->key() !== $plan->destinationContext
            || ! $plan->restrictedStagingRequired
            || ! $plan->externalEffectsInhibited
            || ! $plan->replaySuppressionRequired
            || ! $plan->publicationAuthorityRequiredSeparately) {
            throw new InvalidArgumentException('Backup restore work registration is unavailable.');
        }

        return new ControlledGovernanceWork(
            $workId,
            $plan->operationId,
            GovernanceWorkKind::BackupOrDisasterRecovery,
            $sourceScope,
            $targetScope,
            self::selectionFingerprint($plan, $sourceScope, $targetScope),
            $authorityEvidenceReference,
            [
                'backup:'.$plan->backupId->value,
                'manifest:'.$plan->manifestFingerprint,
                $plan->reconciliationEvidenceReference,
                'target_version:'.$plan->expectedTargetVersion,
            ],
            $plan->sourceCutoff,
            null,
            null,
        );
    }

    public static function selectionFingerprint(
        BackupRestoreSafetyPlan $plan,
        GovernanceWorkScope $sourceScope,
        GovernanceWorkScope $targetScope,
    ): string {
        return hash('sha256', json_encode([
            $plan->operationId->value,
            $plan->backupId->value,
            $plan->manifestFingerprint,
            $plan->reconciliationEvidenceReference,
            $plan->sourceCutoff->format('Y-m-d\TH:i:s.uP'),
            $plan->sourceScopeReference,
            $sourceScope->key(),
            $targetScope->key(),
            $plan->expectedTargetVersion,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
