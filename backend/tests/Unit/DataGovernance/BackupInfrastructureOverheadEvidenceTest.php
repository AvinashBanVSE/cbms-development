<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupInfrastructureOverheadEvidence;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupInfrastructureOverheadEvidenceTest extends TestCase
{
    public function test_provider_backup_and_replication_bytes_are_separate_from_customer_usage(): void
    {
        $evidence = new BackupInfrastructureOverheadEvidence(
            CanonicalIdentifier::generate(), 'measurement:provider-period-1',
            new DateTimeImmutable('2026-01-04T00:00:00Z'), 8192, 4096, 'evidence:provider-report-1',
        );

        self::assertSame(8192, $evidence->backupStorageBytes);
        self::assertSame(4096, $evidence->replicationStorageBytes);
        self::assertTrue($evidence->hasCompleteMeasurements());
        self::assertFalse(property_exists($evidence, 'customerId'));
    }

    public function test_unknown_component_remains_unknown_and_zero_is_a_measured_value(): void
    {
        $backupOnly = new BackupInfrastructureOverheadEvidence(
            CanonicalIdentifier::generate(), 'measurement:backup-only',
            new DateTimeImmutable('2026-01-04T00:00:00Z'), 0, null, 'evidence:provider-report-2',
        );

        self::assertSame(0, $backupOnly->backupStorageBytes);
        self::assertNull($backupOnly->replicationStorageBytes);
        self::assertFalse($backupOnly->hasCompleteMeasurements());
    }

    public function test_negative_or_entirely_unknown_overhead_is_rejected(): void
    {
        foreach ([[-1, null], [null, -1], [null, null]] as [$backupBytes, $replicationBytes]) {
            try {
                new BackupInfrastructureOverheadEvidence(
                    CanonicalIdentifier::generate(), 'measurement:provider-period-1',
                    new DateTimeImmutable('2026-01-04T00:00:00Z'), $backupBytes, $replicationBytes,
                    'evidence:provider-report-1',
                );
                self::fail('Invalid provider overhead measurements were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup infrastructure overhead evidence is unavailable.', $exception->getMessage());
            }
        }
    }
}
