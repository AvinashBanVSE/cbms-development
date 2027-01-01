<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\ArchiveRestoreMode;
use App\Domain\DataGovernance\ArchiveRestorePlan;
use App\Domain\DataGovernance\ArchiveRestorePublicationEvidence;
use App\Domain\DataGovernance\ArchiveRestorePublicationLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveRestorePublicationLifecycleTest extends TestCase
{
    public function test_fresh_exact_scope_evidence_only_builds_a_separate_authority_preflight(): void
    {
        $request = $this->request();
        $plan = ArchiveRestorePublicationLifecycle::plan($request, $this->evidence($request));

        self::assertSame($request->operationId, $plan->operationId);
        self::assertSame($request->archiveId, $plan->archiveId);
        self::assertSame($request->sourceArchiveVersion, $plan->sourceArchiveVersion);
        self::assertSame($request->sourceManifestFingerprint, $plan->sourceManifestFingerprint);
        self::assertSame($request->sourceScope, $plan->sourceScope);
        self::assertSame($request->sourceContext, $plan->sourceContext);
        self::assertSame($request->sourceCutoff, $plan->sourceCutoff);
        self::assertSame($request->destinationContext, $plan->destinationContext);
        self::assertSame($request->purpose, $plan->purpose);
        self::assertSame($request->targetIdentity, $plan->targetIdentity);
        self::assertSame($request->expectedTargetState, $plan->targetState);
        self::assertSame($request->expectedTargetVersion, $plan->targetVersion);
        self::assertTrue($plan->requiresSeparatePublicationAuthority);
        self::assertTrue($plan->requiresAtomicPublication);
    }

    public function test_every_unresolved_publication_recheck_fails_closed(): void
    {
        foreach (array_keys($this->facts()) as $failed) {
            $request = $this->request();
            try {
                ArchiveRestorePublicationLifecycle::plan(
                    $request,
                    $this->evidence($request, [$failed => null]),
                );
                self::fail("Unresolved publication fact {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore publication preflight is incomplete.', $exception->getMessage());
            }
        }
    }

    public function test_isolated_inspection_never_enters_operational_publication_preflight(): void
    {
        $request = new ArchiveRestorePlan(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            2,
            str_repeat('a', 64),
            'business',
            'organization',
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            'organization:current',
            ArchiveRestoreMode::IsolatedInspection,
            'integrity verification',
            null,
            null,
            null,
            true,
            true,
            true,
        );

        try {
            ArchiveRestorePublicationLifecycle::plan($request, $this->evidence($request));
            self::fail('Isolated inspection became eligible for operational publication.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive restore publication preflight is incomplete.', $exception->getMessage());
        }
    }

    public function test_publication_preflight_requires_a_canonical_mandatory_audit_reference(): void
    {
        $request = $this->request();

        try {
            ArchiveRestorePublicationLifecycle::plan(
                $request,
                $this->evidence($request, [], 'unsafe audit reference'),
            );
            self::fail('Publication with an unsafe mandatory audit reference was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive restore publication preflight is incomplete.', $exception->getMessage());
        }
    }

    public function test_publication_requires_exact_live_target_identity_state_and_version(): void
    {
        $request = $this->request();
        $invalidTargets = [
            $this->requestWithTarget($request, null, 'active', 7),
            $this->requestWithTarget($request, 'record:exact', null, 7),
            $this->requestWithTarget($request, 'record:exact', 'active', null),
            $this->requestWithTarget($request, 'record:exact', 'active', -1),
            $this->requestWithTarget($request, 'record:exact', "active\0", 7),
        ];

        foreach ($invalidTargets as $invalidRequest) {
            try {
                ArchiveRestorePublicationLifecycle::plan($invalidRequest, $this->evidence($invalidRequest));
                self::fail('Publication without an exact live target binding was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore publication preflight is incomplete.', $exception->getMessage());
            }
        }
    }

    private function requestWithTarget(
        ArchiveRestorePlan $request,
        ?string $targetIdentity,
        ?string $targetState,
        ?int $targetVersion,
    ): ArchiveRestorePlan {
        return new ArchiveRestorePlan(
            $request->operationId,
            $request->archiveId,
            $request->sourceArchiveVersion,
            $request->sourceManifestFingerprint,
            $request->sourceScope,
            $request->sourceContext,
            $request->sourceCutoff,
            $request->destinationContext,
            $request->mode,
            $request->purpose,
            $targetIdentity,
            $targetState,
            $targetVersion,
            true,
            true,
            true,
        );
    }

    private function requestWithSourceMetadata(
        ArchiveRestorePlan $request,
        string $sourceScope,
        string $sourceContext,
        DateTimeImmutable $sourceCutoff,
    ): ArchiveRestorePlan {
        return new ArchiveRestorePlan(
            $request->operationId,
            $request->archiveId,
            $request->sourceArchiveVersion,
            $request->sourceManifestFingerprint,
            $sourceScope,
            $sourceContext,
            $sourceCutoff,
            $request->destinationContext,
            $request->mode,
            $request->purpose,
            $request->targetIdentity,
            $request->expectedTargetState,
            $request->expectedTargetVersion,
            true,
            true,
            true,
        );
    }

    public function test_evidence_cannot_be_reused_after_target_or_staging_boundary_changes(): void
    {
        $request = $this->request();
        $evidence = $this->evidence($request);
        $changedTarget = new ArchiveRestorePlan(
            $request->operationId,
            $request->archiveId,
            $request->sourceArchiveVersion,
            $request->sourceManifestFingerprint,
            $request->sourceScope,
            $request->sourceContext,
            $request->sourceCutoff,
            $request->destinationContext,
            $request->mode,
            $request->purpose,
            $request->targetIdentity,
            'suspended',
            $request->expectedTargetVersion,
            true,
            true,
            true,
        );
        $unsafeStaging = new ArchiveRestorePlan(
            $request->operationId,
            $request->archiveId,
            $request->sourceArchiveVersion,
            $request->sourceManifestFingerprint,
            $request->sourceScope,
            $request->sourceContext,
            $request->sourceCutoff,
            $request->destinationContext,
            $request->mode,
            $request->purpose,
            $request->targetIdentity,
            $request->expectedTargetState,
            $request->expectedTargetVersion,
            true,
            false,
            true,
        );
        $changedVersion = new ArchiveRestorePlan(
            $request->operationId,
            $request->archiveId,
            $request->sourceArchiveVersion + 1,
            $request->sourceManifestFingerprint,
            $request->sourceScope,
            $request->sourceContext,
            $request->sourceCutoff,
            $request->destinationContext,
            $request->mode,
            $request->purpose,
            $request->targetIdentity,
            $request->expectedTargetState,
            $request->expectedTargetVersion,
            true,
            true,
            true,
        );
        $changedMode = new ArchiveRestorePlan(
            $request->operationId,
            $request->archiveId,
            $request->sourceArchiveVersion,
            $request->sourceManifestFingerprint,
            $request->sourceScope,
            $request->sourceContext,
            $request->sourceCutoff,
            $request->destinationContext,
            ArchiveRestoreMode::IsolatedInspection,
            $request->purpose,
            $request->targetIdentity,
            $request->expectedTargetState,
            $request->expectedTargetVersion,
            true,
            true,
            true,
        );
        $changedSourceScope = $this->requestWithSourceMetadata($request, 'another-scope', $request->sourceContext, $request->sourceCutoff);
        $changedSourceContext = $this->requestWithSourceMetadata($request, $request->sourceScope, 'another-context', $request->sourceCutoff);
        $changedSourceCutoff = $this->requestWithSourceMetadata(
            $request,
            $request->sourceScope,
            $request->sourceContext,
            new DateTimeImmutable('2026-01-02T00:00:00Z'),
        );

        foreach ([$changedTarget, $unsafeStaging, $changedVersion, $changedMode, $changedSourceScope,
            $changedSourceContext, $changedSourceCutoff] as $changedRequest) {
            try {
                ArchiveRestorePublicationLifecycle::plan($changedRequest, $evidence);
                self::fail('Publication evidence was reused after its target or staging boundary changed.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore publication preflight is incomplete.', $exception->getMessage());
            }
        }
    }

    private function request(): ArchiveRestorePlan
    {
        return new ArchiveRestorePlan(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            2,
            str_repeat('a', 64),
            'business',
            'organization',
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            'organization:current',
            ArchiveRestoreMode::MissingRepresentationRecovery,
            'recovery',
            'record:exact',
            'active',
            7,
            true,
            true,
            true,
        );
    }

    /** @param array<string, bool|null> $overrides */
    private function evidence(
        ArchiveRestorePlan $request,
        array $overrides = [],
        string $auditEvidenceReference = 'audit:restore-publication-check',
    ): ArchiveRestorePublicationEvidence {
        $facts = array_replace($this->facts(), $overrides);

        return new ArchiveRestorePublicationEvidence(
            $request->operationId,
            $request->archiveId,
            $request->sourceArchiveVersion,
            $request->sourceManifestFingerprint,
            $request->sourceScope,
            $request->sourceContext,
            $request->sourceCutoff,
            $request->destinationContext,
            $request->mode,
            $request->purpose,
            $request->targetIdentity,
            $request->expectedTargetState,
            $request->expectedTargetVersion,
            ...array_merge(array_values($facts), [
                'evidence:restore-publication-check',
                $auditEvidenceReference,
            ]),
        );
    }

    /** @return array<string, bool|null> */
    private function facts(): array
    {
        return [
            'currentRestoreAuthority' => true,
            'sourceQualificationCurrent' => true,
            'currentRestrictionsRechecked' => true,
            'preservationHoldsResolvedOrPreserved' => true,
            'disposalMarkersRechecked' => true,
            'targetConflictRechecked' => true,
            'schemaIdentityClassificationAndDependenciesVerified' => true,
            'stagingIsolationAndSideEffectSuppressionVerified' => true,
            'atomicPublicationBoundaryPrepared' => true,
            'auditAvailable' => true,
        ];
    }
}
