<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ControlledGovernanceWorkTest extends TestCase
{
    public function test_registered_work_kinds_share_the_initial_pending_contract(): void
    {
        foreach (GovernanceWorkKind::cases() as $kind) {
            $work = $this->work($kind);
            self::assertSame($kind, $work->kind);
            self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
            self::assertSame(1, $work->initialVersion());
        }
    }

    public function test_record_binds_selection_scope_authority_versions_and_times(): void
    {
        $work = $this->work();
        self::assertSame('organization:org-1', $work->sourceScope->key());
        self::assertSame('provider:provider-2', $work->targetScope?->key());
        self::assertSame(hash('sha256', 'selection'), $work->selectionFingerprint);
        self::assertSame('authority:decision-1', $work->authorityEvidenceReference);
        self::assertSame(['policy:version-2', 'format:version-3'], $work->versionReferences);
        self::assertSame('2026-01-01', $work->sourceCutoff->format('Y-m-d'));
        self::assertSame('2026-01-05', $work->dueAt?->format('Y-m-d'));
        self::assertSame('2026-01-20', $work->expiresAt?->format('Y-m-d'));
    }

    public function test_work_and_logical_operation_ids_must_be_distinct(): void
    {
        $id = CanonicalIdentifier::generate();
        try {
            new ControlledGovernanceWork(
                $id, $id, GovernanceWorkKind::Archival, new GovernanceWorkScope('organization', 'org-1'), null,
                hash('sha256', 'selection'), 'authority:decision-1', ['policy:version-2'],
                new DateTimeImmutable('2026-01-01'), null, null,
            );
            self::fail('The work and logical operation identities were conflated.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Governance work contract unavailable.', $exception->getMessage());
        }
    }

    public function test_empty_selection_invalid_authority_missing_versions_and_reversed_timing_are_rejected(): void
    {
        $valid = $this->work();
        $invalidCases = [
            ['selectionFingerprint' => 'not-a-digest'],
            ['authorityEvidenceReference' => ''],
            ['versionReferences' => []],
            ['versionReferences' => ['policy' => 'policy:version-2']],
            ['dueAt' => new DateTimeImmutable('2026-01-21')],
        ];

        foreach ($invalidCases as $overrides) {
            $values = [
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $valid->kind,
                $valid->sourceScope, $valid->targetScope, $valid->selectionFingerprint,
                $valid->authorityEvidenceReference, $valid->versionReferences, $valid->sourceCutoff,
                $valid->dueAt, $valid->expiresAt,
            ];
            $fields = array_combine([
                'workId', 'logicalOperationId', 'kind', 'sourceScope', 'targetScope', 'selectionFingerprint',
                'authorityEvidenceReference', 'versionReferences', 'sourceCutoff', 'dueAt', 'expiresAt',
            ], $values);
            foreach ($overrides as $field => $value) {
                $fields[$field] = $value;
            }
            try {
                new ControlledGovernanceWork(...array_values($fields));
                self::fail('Invalid governance work contract data was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertContains($exception->getMessage(), [
                    'Governance work contract unavailable.',
                    'Governance work version references unavailable.',
                ]);
            }
        }
    }

    private function work(GovernanceWorkKind $kind = GovernanceWorkKind::Archival): ControlledGovernanceWork
    {
        return new ControlledGovernanceWork(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            $kind,
            new GovernanceWorkScope('organization', 'org-1'),
            new GovernanceWorkScope('provider', 'provider-2'),
            hash('sha256', 'selection'),
            'authority:decision-1',
            ['policy:version-2', 'format:version-3'],
            new DateTimeImmutable('2026-01-01'),
            new DateTimeImmutable('2026-01-05'),
            new DateTimeImmutable('2026-01-20'),
        );
    }
}
