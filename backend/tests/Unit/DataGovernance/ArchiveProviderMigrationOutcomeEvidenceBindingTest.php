<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ArchiveProviderMigrationOutcomeEvidenceBinding;
use App\Application\DataGovernance\ArchiveProviderMigrationWorkRegistration;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveProviderMigrationOutcomeEvidence;
use App\Domain\DataGovernance\ArchiveProviderMigrationPlan;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveProviderMigrationOutcomeEvidenceBindingTest extends TestCase
{
    public function test_verified_migration_outcome_binds_to_exact_registered_work(): void
    {
        [$plan, $work] = $this->registeredWork();

        ArchiveProviderMigrationOutcomeEvidenceBinding::assertMatches($work, $plan, $this->outcome($plan));
        self::assertTrue($plan->retainCurrentCopyUntilDestinationVerified);
    }

    public function test_changed_selection_or_unretained_source_cannot_complete_work(): void
    {
        [$plan, $work] = $this->registeredWork();

        foreach ([
            ['archiveVersion' => $plan->expectedArchiveVersion + 1],
            ['sourceObjectVersion' => $plan->expectedObjectVersion + 1],
            ['destinationObjectReference' => ObjectStorageReference::fromStrings('archive', 'other-destination')],
            ['operationId' => CanonicalIdentifier::generate()],
            ['sourceCopyRetainedThroughCutover' => false],
        ] as $changes) {
            try {
                ArchiveProviderMigrationOutcomeEvidenceBinding::assertMatches($work, $plan, $this->outcome($plan, $changes));
                self::fail('Outcome for a changed or unsafe migration selection was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive provider migration outcome evidence does not match registered work.', $exception->getMessage());
            }
        }

        $tamperedWork = new ControlledGovernanceWork(
            $work->workId,
            $work->logicalOperationId,
            $work->kind,
            $work->sourceScope,
            $work->targetScope,
            hash('sha256', 'different registered migration selection'),
            $work->authorityEvidenceReference,
            $work->versionReferences,
            $work->sourceCutoff,
            $work->dueAt,
            $work->expiresAt,
        );
        try {
            ArchiveProviderMigrationOutcomeEvidenceBinding::assertMatches($tamperedWork, $plan, $this->outcome($plan));
            self::fail('Outcome for work with a changed registered selection fingerprint was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration outcome evidence does not match registered work.', $exception->getMessage());
        }
    }

    public function test_outcome_before_source_cutoff_is_rejected(): void
    {
        [$plan, $work] = $this->registeredWork();

        try {
            ArchiveProviderMigrationOutcomeEvidenceBinding::assertMatches(
                $work,
                $plan,
                $this->outcome($plan, ['occurredAt' => new DateTimeImmutable('2025-12-31T23:59:59Z')]),
            );
            self::fail('Outcome predating the source cutoff was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration outcome evidence does not match registered work.', $exception->getMessage());
        }
    }

    /** @return array{ArchiveProviderMigrationPlan, ControlledGovernanceWork} */
    private function registeredWork(): array
    {
        $plan = new ArchiveProviderMigrationPlan(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), str_repeat('a', 64),
            new DateTimeImmutable('2026-01-01T00:00:00Z'), 3, 2,
            ObjectStorageReference::fromStrings('archive', 'source-object'),
            ObjectStorageReference::fromStrings('archive', 'destination-object'), true, true,
        );

        return [$plan, ArchiveProviderMigrationWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, 'migration_authority:proof-1',
        )];
    }

    /** @param array<string, mixed> $changes */
    private function outcome(ArchiveProviderMigrationPlan $plan, array $changes = []): ArchiveProviderMigrationOutcomeEvidence
    {
        $values = array_replace([
            'operationId' => $plan->operationId,
            'archiveId' => $plan->archiveId,
            'sourceManifestFingerprint' => $plan->sourceManifestFingerprint,
            'archiveVersion' => $plan->expectedArchiveVersion,
            'sourceObjectVersion' => $plan->expectedObjectVersion,
            'sourceObjectReference' => $plan->currentObjectReference,
            'destinationObjectReference' => $plan->destinationObjectReference,
            'destinationVerificationEvidenceReference' => 'migration_verification:verified-1',
            'authorityCutoverEvidenceReference' => 'migration_cutover:cutover-1',
            'sourceCopyRetainedThroughCutover' => true,
            'occurredAt' => new DateTimeImmutable('2026-01-02T00:00:00Z'),
        ], $changes);

        return new ArchiveProviderMigrationOutcomeEvidence(...array_values($values));
    }
}
