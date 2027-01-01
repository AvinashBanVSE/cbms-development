<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRecoveryOutcomeEvidence;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryOutcomeEvidenceTest extends TestCase
{
    public function test_actual_recovery_facts_and_release_evidence_are_recorded_separately(): void
    {
        $source = $this->verifiedManifest();
        $outcome = BackupRecoveryOutcomeEvidence::record(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $source,
            new DateTimeImmutable('2026-01-04T00:00:00Z'), 2, 18, 'evidence:aggregate-counts-1',
            'evidence:verification-1', 'evidence:replay-suppression-1', 'evidence:reconciliation-1',
            true, 'evidence:release-approval-1',
        );

        self::assertSame($source->backupId, $outcome->backupId);
        self::assertSame($source->fingerprint(), $outcome->manifestFingerprint);
        self::assertSame(2, $outcome->lostRecordCount);
        self::assertSame(18, $outcome->recoveredRecordCount);
        self::assertEquals(new DateTimeImmutable('2026-01-04T00:00:00Z'), $outcome->actualRecoveryCutoff);
        self::assertTrue($outcome->hasApprovedProductionReleaseEvidence());
    }

    public function test_unknown_counts_and_unapproved_release_are_not_promoted_to_success(): void
    {
        $outcome = BackupRecoveryOutcomeEvidence::record(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $this->verifiedManifest(),
            new DateTimeImmutable('2026-01-04T00:00:00Z'), null, null, null,
            'evidence:verification-2', 'evidence:replay-suppression-2', 'evidence:reconciliation-2',
            null, null,
        );

        self::assertNull($outcome->lostRecordCount);
        self::assertNull($outcome->recoveredRecordCount);
        self::assertFalse($outcome->hasApprovedProductionReleaseEvidence());
    }

    public function test_known_counts_require_evidence_and_approved_release_requires_its_own_reference(): void
    {
        foreach ([
            [1, null, null, null],
            [null, null, null, true],
        ] as [$lostCount, $countEvidence, $releaseEvidence, $releaseApproved]) {
            try {
                BackupRecoveryOutcomeEvidence::record(
                    CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $this->verifiedManifest(),
                    new DateTimeImmutable('2026-01-04T00:00:00Z'), $lostCount, null, $countEvidence,
                    'evidence:verification-3', 'evidence:replay-suppression-3', 'evidence:reconciliation-3',
                    $releaseApproved, $releaseEvidence,
                );
                self::fail('Recovery outcome without required evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery outcome evidence is unavailable.', $exception->getMessage());
            }
        }
    }

    private function verifiedManifest(): BackupRecoveryManifest
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }
}
