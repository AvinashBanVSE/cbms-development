<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ArchiveProviderMigrationPlan;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Registers a verified archive move as common Pending work; no provider copy or cutover occurs here. */
final class ArchiveProviderMigrationWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        ArchiveProviderMigrationPlan $plan,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        if ($plan->expectedArchiveVersion < 1 || $plan->expectedObjectVersion < 1
            || $plan->currentObjectReference->key() === $plan->destinationObjectReference->key()
            || preg_match('/^[a-f0-9]{64}$/D', $plan->sourceManifestFingerprint) !== 1
            || ! $plan->retainCurrentCopyUntilDestinationVerified
            || ! $plan->switchAuthoritativeReferenceOnlyAfterVerification) {
            throw new InvalidArgumentException('Archive provider migration work registration is unavailable.');
        }

        $sourceScope = new GovernanceWorkScope(
            $plan->currentObjectReference->scope,
            $plan->currentObjectReference->stableId,
        );
        $targetScope = new GovernanceWorkScope(
            $plan->destinationObjectReference->scope,
            $plan->destinationObjectReference->stableId,
        );

        return new ControlledGovernanceWork(
            $workId,
            $plan->operationId,
            GovernanceWorkKind::ArchiveProviderMigration,
            $sourceScope,
            $targetScope,
            self::selectionFingerprint($plan),
            $authorityEvidenceReference,
            [
                'archive:'.$plan->archiveId->value,
                'manifest:'.$plan->sourceManifestFingerprint,
                'source_object:'.$plan->currentObjectReference->key(),
                'source_object_version:'.$plan->expectedObjectVersion,
                'destination_object:'.$plan->destinationObjectReference->key(),
                'archive_version:'.$plan->expectedArchiveVersion,
            ],
            $plan->sourceCutoff,
            null,
            null,
        );
    }

    public static function selectionFingerprint(ArchiveProviderMigrationPlan $plan): string
    {
        $sourceScope = new GovernanceWorkScope(
            $plan->currentObjectReference->scope,
            $plan->currentObjectReference->stableId,
        );
        $targetScope = new GovernanceWorkScope(
            $plan->destinationObjectReference->scope,
            $plan->destinationObjectReference->stableId,
        );

        return hash('sha256', json_encode([
            $plan->operationId->value,
            $plan->archiveId->value,
            $plan->sourceManifestFingerprint,
            $plan->sourceCutoff->format('Y-m-d\TH:i:s.uP'),
            $plan->expectedArchiveVersion,
            $plan->expectedObjectVersion,
            $sourceScope->key(),
            $targetScope->key(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
