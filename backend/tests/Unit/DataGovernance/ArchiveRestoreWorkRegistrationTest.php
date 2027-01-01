<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ArchiveRestoreWorkRegistration;
use App\Domain\DataGovernance\ArchiveRestorePublicationPlan;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveRestoreWorkRegistrationTest extends TestCase
{
    public function test_archive_restore_is_registered_as_exact_pending_common_work(): void
    {
        $plan = $this->plan();
        $target = new GovernanceWorkScope('organization', 'current');
        $work = ArchiveRestoreWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, $target, 'restore_authority:proof-1',
        );

        self::assertSame(GovernanceWorkKind::RetrievalOrRestore, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame(1, $work->initialVersion());
        self::assertSame($plan->operationId, $work->logicalOperationId);
        self::assertSame('archive:'.$plan->archiveId->value, $work->sourceScope->key());
        self::assertSame($target, $work->targetScope);
        self::assertSame($plan->sourceCutoff, $work->sourceCutoff);
        self::assertSame([
            'archive:'.$plan->archiveId->value,
            'manifest:'.$plan->sourceManifestFingerprint,
            'publication_evidence:'.$plan->evidenceReference,
            $plan->mandatoryAuditEvidenceReference,
            'source_scope:'.$plan->sourceScope,
            'source_context:'.$plan->sourceContext,
        ], $work->versionReferences);
    }

    public function test_wrong_destination_or_missing_publication_gates_cannot_be_registered(): void
    {
        $plan = $this->plan();
        $target = new GovernanceWorkScope('organization', 'current');
        $wrongTarget = new GovernanceWorkScope('organization', 'other');
        $noSeparateAuthority = new ArchiveRestorePublicationPlan(
            $plan->operationId,
            $plan->archiveId,
            $plan->sourceArchiveVersion,
            $plan->sourceManifestFingerprint,
            $plan->sourceScope,
            $plan->sourceContext,
            $plan->sourceCutoff,
            $plan->destinationContext,
            $plan->purpose,
            $plan->targetIdentity,
            $plan->targetState,
            $plan->targetVersion,
            $plan->evidenceReference,
            $plan->mandatoryAuditEvidenceReference,
            false,
            true,
        );

        foreach ([[$wrongTarget, $plan], [$target, $noSeparateAuthority]] as [$attemptTarget, $attemptPlan]) {
            try {
                ArchiveRestoreWorkRegistration::preparePending(
                    CanonicalIdentifier::generate(), $attemptPlan, $attemptTarget, 'restore_authority:proof-1',
                );
                self::fail('Mismatched or unqualified archive restore work was registered.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore work registration is unavailable.', $exception->getMessage());
            }
        }
    }

    private function plan(): ArchiveRestorePublicationPlan
    {
        return new ArchiveRestorePublicationPlan(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            2,
            str_repeat('a', 64),
            'business',
            'organization',
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            'organization:current',
            'recovery',
            'record:exact',
            'active',
            7,
            'evidence:restore-publication-1',
            'audit:restore-publication-1',
            true,
            true,
        );
    }
}
