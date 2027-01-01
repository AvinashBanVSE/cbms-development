<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRecoveryResumeEligibility;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRecoveryTransferCheckpoint;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryResumeEligibilityTest extends TestCase
{
    public function test_exact_qualified_source_and_operation_return_the_opaque_checkpoint_reference(): void
    {
        $source = $this->verifiedManifest();
        $operationId = CanonicalIdentifier::generate();
        $checkpoint = $this->checkpoint($source, $operationId);

        self::assertSame(
            'checkpoint:provider-position-v1',
            BackupRecoveryResumeEligibility::checkpointReference(
                $checkpoint, $source, $operationId, new DateTimeImmutable('2026-01-04T00:00:00Z'),
            ),
        );
        self::assertSame(8192, $checkpoint->transferredBytes);
    }

    public function test_wrong_operation_backup_manifest_or_unqualified_source_is_rejected(): void
    {
        $source = $this->verifiedManifest();
        $operationId = CanonicalIdentifier::generate();
        $checkpoint = $this->checkpoint($source, $operationId);
        $otherSource = $this->verifiedManifest();
        $unqualifiedSource = $this->unverifiedManifest();
        $cases = [
            [$checkpoint, $source, CanonicalIdentifier::generate()],
            [$checkpoint, $otherSource, $operationId],
            [$checkpoint, $unqualifiedSource, $operationId],
        ];

        foreach ($cases as [$targetCheckpoint, $targetSource, $targetOperation]) {
            try {
                BackupRecoveryResumeEligibility::checkpointReference(
                    $targetCheckpoint, $targetSource, $targetOperation,
                    new DateTimeImmutable('2026-01-04T00:00:00Z'),
                );
                self::fail('Checkpoint unrelated to the qualified recovery source was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame(
                    'Backup recovery checkpoint is not eligible for this source.',
                    $exception->getMessage(),
                );
            }
        }
    }

    public function test_checkpoint_before_source_verification_is_rejected(): void
    {
        $source = $this->verifiedManifest();
        $operationId = CanonicalIdentifier::generate();
        $checkpoint = $this->checkpoint($source, $operationId, new DateTimeImmutable('2026-01-02T00:00:00Z'));

        try {
            BackupRecoveryResumeEligibility::checkpointReference(
                $checkpoint, $source, $operationId, new DateTimeImmutable('2026-01-04T00:00:00Z'),
            );
            self::fail('Checkpoint predating source verification was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Backup recovery checkpoint is not eligible for this source.',
                $exception->getMessage(),
            );
        }
    }

    public function test_expired_source_cannot_resume_even_when_its_old_manifest_remains_qualified(): void
    {
        $source = $this->manifestWithExpiry(new DateTimeImmutable('2026-01-05T00:00:00Z'));
        $operationId = CanonicalIdentifier::generate();
        $checkpoint = $this->checkpoint($source, $operationId);

        try {
            BackupRecoveryResumeEligibility::checkpointReference(
                $checkpoint, $source, $operationId, new DateTimeImmutable('2026-01-05T00:00:00Z'),
            );
            self::fail('An expired recovery source was accepted for resumed transfer.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Backup recovery checkpoint is not eligible for this source.',
                $exception->getMessage(),
            );
        }
    }

    private function checkpoint(
        BackupRecoveryManifest $source,
        CanonicalIdentifier $operationId,
        ?DateTimeImmutable $observedAt = null,
    ): BackupRecoveryTransferCheckpoint {
        return new BackupRecoveryTransferCheckpoint(
            CanonicalIdentifier::generate(), $operationId, $source->backupId, $source->fingerprint(),
            'checkpoint:provider-position-v1', 8192,
            $observedAt ?? new DateTimeImmutable('2026-01-04T00:00:00Z'), 'evidence:checkpoint-record-1',
        );
    }

    private function verifiedManifest(): BackupRecoveryManifest
    {
        $manifest = $this->unverifiedManifest();

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function manifestWithExpiry(DateTimeImmutable $expiresAt): BackupRecoveryManifest
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), $expiresAt, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function unverifiedManifest(): BackupRecoveryManifest
    {
        return new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );
    }
}
