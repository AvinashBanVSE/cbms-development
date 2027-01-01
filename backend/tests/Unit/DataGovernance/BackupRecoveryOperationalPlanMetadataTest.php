<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryOperationalPlanMetadata;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryOperationalPlanMetadataTest extends TestCase
{
    public function test_plan_metadata_preserves_existing_recovery_references_and_evidence_lists(): void
    {
        $metadata = $this->metadata();

        self::assertSame('scope:application', $metadata->scopeReference);
        self::assertSame(['dependency:database', 'dependency:object_store'], $metadata->externalDependencyReferences);
        self::assertSame(['sequence:contain', 'sequence:restore', 'sequence:reconcile'], $metadata->safeSequenceReferences);
        self::assertSame(['test:restore-exercise'], $metadata->actualTestEvidenceReferences);
    }

    public function test_missing_duplicate_malformed_or_unordered_references_are_rejected(): void
    {
        $this->assertInvalid(scopeReference: ' ');
        $this->assertInvalid(verifiedRunbookReference: "runbook:\ncurrent");
        $this->assertInvalid(externalDependencyReferences: ['dependency:db', 'dependency:db']);
        $this->assertInvalid(externalDependencyReferences: ['dependency:db' => 'dependency:object']);
        $this->assertInvalid(safeSequenceReferences: []);
        $this->assertInvalid(safeSequenceReferences: ['sequence:restore', "sequence:\xFFreconcile"]);
        $this->assertInvalid(actualTestEvidenceReferences: []);
    }

    private function metadata(): BackupRecoveryOperationalPlanMetadata
    {
        return new BackupRecoveryOperationalPlanMetadata(
            CanonicalIdentifier::generate(),
            'scope:application',
            'approval:recovery-objectives',
            'role:recovery-owner',
            'incident:recovery-process',
            'escalation:operations',
            'priority:foundation-criticality',
            ['dependency:database', 'dependency:object_store'],
            ['sequence:contain', 'sequence:restore', 'sequence:reconcile'],
            'runbook:recovery-v1',
            ['test:restore-exercise'],
        );
    }

    /**
     * @param  array<array-key, mixed>  $externalDependencyReferences
     * @param  array<array-key, mixed>  $safeSequenceReferences
     * @param  array<array-key, mixed>  $actualTestEvidenceReferences
     */
    private function assertInvalid(
        string $scopeReference = 'scope:application',
        array $externalDependencyReferences = ['dependency:database', 'dependency:object_store'],
        array $safeSequenceReferences = ['sequence:contain', 'sequence:restore', 'sequence:reconcile'],
        string $verifiedRunbookReference = 'runbook:recovery-v1',
        array $actualTestEvidenceReferences = ['test:restore-exercise'],
    ): void {
        try {
            new BackupRecoveryOperationalPlanMetadata(
                CanonicalIdentifier::generate(),
                $scopeReference,
                'approval:recovery-objectives',
                'role:recovery-owner',
                'incident:recovery-process',
                'escalation:operations',
                'priority:foundation-criticality',
                $externalDependencyReferences,
                $safeSequenceReferences,
                $verifiedRunbookReference,
                $actualTestEvidenceReferences,
            );
            self::fail('Incomplete or malformed recovery plan metadata was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery operational plan metadata is incomplete.', $exception->getMessage());
        }
    }
}
