<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ArchiveProviderMigrationWorkRegistration;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveProviderMigrationPlan;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveProviderMigrationWorkRegistrationTest extends TestCase
{
    public function test_migration_registers_exact_pending_common_work_and_preserves_source_cutoff(): void
    {
        $plan = $this->plan();
        $work = ArchiveProviderMigrationWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, 'migration_authority:proof-1',
        );

        self::assertSame(GovernanceWorkKind::ArchiveProviderMigration, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame(1, $work->initialVersion());
        self::assertSame($plan->operationId, $work->logicalOperationId);
        self::assertSame($plan->currentObjectReference->key(), $work->sourceScope->key());
        self::assertSame($plan->destinationObjectReference->key(), $work->targetScope?->key());
        self::assertSame($plan->sourceCutoff, $work->sourceCutoff);
        self::assertSame([
            'archive:'.$plan->archiveId->value,
            'manifest:'.$plan->sourceManifestFingerprint,
            'source_object:'.$plan->currentObjectReference->key(),
            'source_object_version:'.$plan->expectedObjectVersion,
            'destination_object:'.$plan->destinationObjectReference->key(),
            'archive_version:'.$plan->expectedArchiveVersion,
        ], $work->versionReferences);
    }

    public function test_unqualified_or_noop_cutover_plan_cannot_be_registered(): void
    {
        $plan = $this->plan();
        $noRetain = new ArchiveProviderMigrationPlan(
            $plan->operationId, $plan->archiveId, $plan->sourceManifestFingerprint, $plan->sourceCutoff,
            $plan->expectedArchiveVersion, $plan->expectedObjectVersion, $plan->currentObjectReference,
            $plan->destinationObjectReference, false, true,
        );
        $noSwitchFence = new ArchiveProviderMigrationPlan(
            $plan->operationId, $plan->archiveId, $plan->sourceManifestFingerprint, $plan->sourceCutoff,
            $plan->expectedArchiveVersion, $plan->expectedObjectVersion, $plan->currentObjectReference,
            $plan->destinationObjectReference, true, false,
        );
        $noOp = new ArchiveProviderMigrationPlan(
            $plan->operationId, $plan->archiveId, $plan->sourceManifestFingerprint, $plan->sourceCutoff,
            $plan->expectedArchiveVersion, $plan->expectedObjectVersion, $plan->currentObjectReference,
            $plan->currentObjectReference, true, true,
        );

        foreach ([$noRetain, $noSwitchFence, $noOp] as $invalidPlan) {
            try {
                ArchiveProviderMigrationWorkRegistration::preparePending(
                    CanonicalIdentifier::generate(), $invalidPlan, 'migration_authority:proof-1',
                );
                self::fail('Unqualified or no-op archive migration work was registered.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive provider migration work registration is unavailable.', $exception->getMessage());
            }
        }
    }

    private function plan(): ArchiveProviderMigrationPlan
    {
        return new ArchiveProviderMigrationPlan(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            str_repeat('a', 64),
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            3,
            2,
            ObjectStorageReference::fromStrings('archive', 'source-object'),
            ObjectStorageReference::fromStrings('archive', 'destination-object'),
            true,
            true,
        );
    }
}
