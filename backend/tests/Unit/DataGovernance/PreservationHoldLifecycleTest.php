<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\PreservationHoldAmendmentEvidence;
use App\Domain\DataGovernance\PreservationHoldCoverageMode;
use App\Domain\DataGovernance\PreservationHoldLifecycle;
use App\Domain\DataGovernance\PreservationHoldReleaseEvidence;
use App\Domain\DataGovernance\PreservationHoldReviewEvidence;
use App\Domain\DataGovernance\PreservationHoldReviewOutcome;
use App\Domain\DataGovernance\PreservationHoldScope;
use App\Domain\DataGovernance\PreservationHoldScopeChange;
use App\Domain\DataGovernance\PreservationHoldScopeKind;
use App\Domain\DataGovernance\PreservationHoldState;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PreservationHoldLifecycleTest extends TestCase
{
    public function test_successful_review_confirms_active_without_releasing_hold(): void
    {
        $reviewId = CanonicalIdentifier::generate();
        $holdId = CanonicalIdentifier::generate();
        $reviewedAt = new \DateTimeImmutable('2026-03-01T00:00:00Z');
        $plan = PreservationHoldLifecycle::planReview(
            $reviewId, $holdId, 4, $reviewedAt,
            $this->reviewEvidence($reviewId, $holdId, 4, $reviewedAt, true, true, true, true, true, true),
        );

        self::assertSame($reviewId, $plan->reviewId);
        self::assertSame($holdId, $plan->holdId);
        self::assertSame(PreservationHoldReviewOutcome::ConfirmedActive, $plan->outcome);
        self::assertSame('audit:hold-review-1', $plan->mandatoryAuditEvidenceReference);
    }

    public function test_missing_or_unresolved_review_facts_escalate_without_releasing_hold(): void
    {
        $reviewId = CanonicalIdentifier::generate();
        $holdId = CanonicalIdentifier::generate();
        $reviewedAt = new \DateTimeImmutable('2026-03-01T00:00:00Z');
        $plan = PreservationHoldLifecycle::planReview(
            $reviewId, $holdId, 2, $reviewedAt,
            $this->reviewEvidence($reviewId, $holdId, 2, $reviewedAt, true, true, null, false, true, true),
        );

        self::assertSame(PreservationHoldReviewOutcome::EscalationRequired, $plan->outcome);
    }

    public function test_review_without_safe_audit_evidence_escalates_and_does_not_claim_confirmation(): void
    {
        $reviewId = CanonicalIdentifier::generate();
        $holdId = CanonicalIdentifier::generate();
        $reviewedAt = new \DateTimeImmutable('2026-03-01T00:00:00Z');
        foreach ([null, 'unsafe reference'] as $auditReference) {
            $plan = PreservationHoldLifecycle::planReview(
                $reviewId, $holdId, 2, $reviewedAt,
                $this->reviewEvidence($reviewId, $holdId, 2, $reviewedAt, true, true, true, true, true, true,
                    auditReference: $auditReference),
            );

            self::assertSame(PreservationHoldReviewOutcome::EscalationRequired, $plan->outcome);
            self::assertNull($plan->mandatoryAuditEvidenceReference);
        }
    }

    public function test_review_before_due_date_is_not_accepted_as_required_review(): void
    {
        $reviewId = CanonicalIdentifier::generate();
        $holdId = CanonicalIdentifier::generate();
        $reviewedAt = new \DateTimeImmutable('2026-03-01T00:00:00Z');
        try {
            PreservationHoldLifecycle::planReview(
                $reviewId, $holdId, 1, $reviewedAt,
                $this->reviewEvidence($reviewId, $holdId, 1, $reviewedAt, true, true, true, true, false, true),
            );
            self::fail('A not-due review was accepted as an effective review operation.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold review is not eligible.', $exception->getMessage());
        }
    }

    public function test_review_evidence_cannot_be_reused_for_another_review_or_hold_version(): void
    {
        $reviewId = CanonicalIdentifier::generate();
        $holdId = CanonicalIdentifier::generate();
        $reviewedAt = new \DateTimeImmutable('2026-03-01T00:00:00Z');
        $evidence = $this->reviewEvidence($reviewId, $holdId, 4, $reviewedAt, true, true, true, true, true, true);

        foreach ([
            [CanonicalIdentifier::generate(), $holdId, 4, $reviewedAt],
            [$reviewId, $holdId, 5, $reviewedAt],
        ] as [$attemptReviewId, $attemptHoldId, $version, $at]) {
            try {
                PreservationHoldLifecycle::planReview($attemptReviewId, $attemptHoldId, $version, $at, $evidence);
                self::fail('Evidence for another preservation hold review was reused.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_scope_change_plan_is_linked_versioned_and_does_not_rewrite_the_hold(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $amendmentId = CanonicalIdentifier::generate();
        $previousScope = new PreservationHoldScope(
            PreservationHoldScopeKind::Record, 'organization', 'record-1', PreservationHoldCoverageMode::FixedMembership,
        );
        $scope = new PreservationHoldScope(
            PreservationHoldScopeKind::RecordSet, 'organization', 'records-1', PreservationHoldCoverageMode::FixedMembership,
        );

        $plan = PreservationHoldLifecycle::planScopeAmendment(
            $amendmentId, $holdId, 3, $previousScope, $scope, PreservationHoldScopeChange::Narrowing, 'reason:scope-review',
            new \DateTimeImmutable('2026-02-01T00:00:00Z'),
            $this->amendmentEvidence($amendmentId, $holdId, 3, $previousScope, $scope,
                PreservationHoldScopeChange::Narrowing, 'reason:scope-review', new \DateTimeImmutable('2026-02-01T00:00:00Z')),
        );

        self::assertSame($amendmentId, $plan->amendmentId);
        self::assertSame($holdId, $plan->holdId);
        self::assertSame(3, $plan->expectedHoldVersion);
        self::assertSame($previousScope, $plan->previousScope);
        self::assertSame($scope, $plan->newScope);
        self::assertNull($plan->applicableApprovalReference);
    }

    public function test_scope_amendment_rejects_a_hold_version_that_cannot_advance(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $amendmentId = CanonicalIdentifier::generate();
        $previousScope = $this->scope(PreservationHoldScopeKind::Record, 'record-1');
        $newScope = $this->scope(PreservationHoldScopeKind::RecordSet, 'records-1');
        $change = PreservationHoldScopeChange::Narrowing;
        $reason = 'reason:scope-review';
        $effectiveAt = new \DateTimeImmutable('2026-02-01T00:00:00Z');

        try {
            PreservationHoldLifecycle::planScopeAmendment(
                $amendmentId, $holdId, PHP_INT_MAX, $previousScope, $newScope, $change, $reason, $effectiveAt,
                $this->amendmentEvidence(
                    $amendmentId, $holdId, PHP_INT_MAX, $previousScope, $newScope, $change, $reason, $effectiveAt,
                ),
            );
            self::fail('Scope amendment accepted a hold version that cannot advance.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
        }
    }

    public function test_broadening_requires_its_own_bounded_justification_and_all_changes_fail_closed(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $amendmentId = CanonicalIdentifier::generate();
        $previousScope = new PreservationHoldScope(
            PreservationHoldScopeKind::Record, 'organization', 'record-1', PreservationHoldCoverageMode::FixedMembership,
        );
        $scope = new PreservationHoldScope(
            PreservationHoldScopeKind::Context, 'organization', 'org-1', PreservationHoldCoverageMode::FixedMembership,
        );
        try {
            PreservationHoldLifecycle::planScopeAmendment(
                $amendmentId, $holdId, 2, $previousScope, $scope, PreservationHoldScopeChange::Broadening, 'reason:expanded',
                new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                $this->amendmentEvidence($amendmentId, $holdId, 2, $previousScope, $scope,
                    PreservationHoldScopeChange::Broadening, 'reason:expanded', new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                    ['broadeningBoundedAndJustified' => null]),
            );
            self::fail('Broadening without bounded justification was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
        }

        try {
            PreservationHoldLifecycle::planScopeAmendment(
                $amendmentId, $holdId, 2, $previousScope, $scope, PreservationHoldScopeChange::Other, 'reason:changed',
                new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                $this->amendmentEvidence($amendmentId, $holdId, 2, $previousScope, $scope,
                    PreservationHoldScopeChange::Other, 'reason:changed', new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                    ['currentAuthorityVerified' => null]),
            );
            self::fail('An amendment without current authority was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
        }
    }

    public function test_scope_amendment_rejects_a_noop_and_requires_a_linked_distinct_identity(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $amendmentId = CanonicalIdentifier::generate();
        $scope = new PreservationHoldScope(
            PreservationHoldScopeKind::Record, 'organization', 'record-1', PreservationHoldCoverageMode::FixedMembership,
        );

        try {
            PreservationHoldLifecycle::planScopeAmendment(
                $amendmentId, $holdId, 1, $scope, $scope, PreservationHoldScopeChange::Other,
                'reason:scope-review', new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                $this->amendmentEvidence($amendmentId, $holdId, 1, $scope, $scope,
                    PreservationHoldScopeChange::Other, 'reason:scope-review', new \DateTimeImmutable('2026-02-01T00:00:00Z')),
            );
            self::fail('A no-op scope amendment was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
        }

        try {
            $newScope = new PreservationHoldScope(
                PreservationHoldScopeKind::RecordSet, 'organization', 'record-set-1', PreservationHoldCoverageMode::FixedMembership,
            );
            PreservationHoldLifecycle::planScopeAmendment(
                $holdId, $holdId, 1, $scope, $newScope, PreservationHoldScopeChange::Narrowing, 'reason:scope-review',
                new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                $this->amendmentEvidence($holdId, $holdId, 1, $scope, $newScope, PreservationHoldScopeChange::Narrowing,
                    'reason:scope-review', new \DateTimeImmutable('2026-02-01T00:00:00Z')),
            );
            self::fail('An amendment sharing the hold identity was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
        }
    }

    public function test_required_amendment_approval_is_bound_to_the_prepared_plan(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $amendmentId = CanonicalIdentifier::generate();
        $previousScope = $this->scope(PreservationHoldScopeKind::Record, 'record-1');
        $newScope = $this->scope(PreservationHoldScopeKind::RecordSet, 'records-1');
        $change = PreservationHoldScopeChange::Narrowing;
        $reason = 'reason:scope-review';
        $effectiveAt = new \DateTimeImmutable('2026-02-01T00:00:00Z');
        $plan = PreservationHoldLifecycle::planScopeAmendment(
            $amendmentId, $holdId, 3, $previousScope, $newScope, $change, $reason, $effectiveAt,
            $this->amendmentEvidence($amendmentId, $holdId, 3, $previousScope, $newScope, $change, $reason, $effectiveAt,
                ['approvalRequired' => true, 'applicableApprovalSatisfied' => true,
                    'applicableApprovalReference' => 'approval:hold-amendment-1']),
        );

        self::assertSame('approval:hold-amendment-1', $plan->applicableApprovalReference);

        foreach ([null, 'unsafe reference'] as $invalidReference) {
            try {
                PreservationHoldLifecycle::planScopeAmendment(
                    $amendmentId, $holdId, 3, $previousScope, $newScope, $change, $reason, $effectiveAt,
                    $this->amendmentEvidence($amendmentId, $holdId, 3, $previousScope, $newScope, $change, $reason, $effectiveAt,
                        ['approvalRequired' => true, 'applicableApprovalSatisfied' => true,
                            'applicableApprovalReference' => $invalidReference]),
                );
                self::fail('Required amendment approval without a safe reference was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_amendment_evidence_cannot_be_reused_for_another_amendment_or_version(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $amendmentId = CanonicalIdentifier::generate();
        $previousScope = $this->scope(PreservationHoldScopeKind::Record, 'record-1');
        $newScope = $this->scope(PreservationHoldScopeKind::RecordSet, 'records-1');
        $effectiveAt = new \DateTimeImmutable('2026-02-01T00:00:00Z');
        $change = PreservationHoldScopeChange::Narrowing;
        $reason = 'reason:scope-review';
        $evidence = $this->amendmentEvidence(
            $amendmentId, $holdId, 3, $previousScope, $newScope, $change, $reason, $effectiveAt,
        );

        foreach ([[CanonicalIdentifier::generate(), $holdId, 3], [$amendmentId, $holdId, 4]] as [$attemptId, $attemptHold, $version]) {
            try {
                PreservationHoldLifecycle::planScopeAmendment(
                    $attemptId, $attemptHold, $version, $previousScope, $newScope, $change, $reason, $effectiveAt, $evidence,
                );
                self::fail('Evidence for another hold scope amendment was reused.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    #[Test]
    public function active_hold_release_requires_current_authority_approval_and_overlap_review(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $plan = PreservationHoldLifecycle::planRelease(
            $holdId,
            7,
            PreservationHoldState::Active,
            $this->evidence($holdId, 7),
        );

        self::assertSame($holdId->value, $plan->holdId->value);
        self::assertSame(7, $plan->expectedVersion);
        self::assertSame(PreservationHoldState::Active, $plan->from);
        self::assertSame(PreservationHoldState::Released, $plan->to);
        self::assertSame('Verified release basis', $plan->reason);
        self::assertSame('approval:hold-release-1', $plan->approvalReference);
        self::assertSame('audit:hold-release-1', $plan->mandatoryAuditEvidenceReference);
    }

    #[Test]
    public function hold_release_rejects_a_version_that_cannot_advance(): void
    {
        $holdId = CanonicalIdentifier::generate();

        try {
            PreservationHoldLifecycle::planRelease(
                $holdId, PHP_INT_MAX, PreservationHoldState::Active, $this->evidence($holdId, PHP_INT_MAX),
            );
            self::fail('Hold release accepted a version that cannot advance.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold release is not eligible.', $exception->getMessage());
        }
    }

    #[Test]
    public function release_can_proceed_without_separate_approval_only_when_the_contract_says_it_is_not_required(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $plan = PreservationHoldLifecycle::planRelease(
            $holdId,
            7,
            PreservationHoldState::Active,
            $this->evidence(
                $holdId, 7, approvalRequired: false, approvalSatisfied: null, approvalReference: null,
            ),
        );

        self::assertSame(PreservationHoldState::Released, $plan->to);
    }

    #[Test]
    public function unresolved_or_missing_release_checks_fail_closed(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $version = 1;
        $incomplete = [
            $this->evidence($holdId, $version, releaseAuthorityVerified: null),
            $this->evidence($holdId, $version, releaseAuthorityVerified: false),
            $this->evidence($holdId, $version, approvalSatisfied: null),
            $this->evidence($holdId, $version, approvalSatisfied: false),
            $this->evidence($holdId, $version, approvalReference: null),
            $this->evidence($holdId, $version, approvalRequired: false, approvalSatisfied: true),
            $this->evidence($holdId, $version, approvalRequired: false, approvalSatisfied: null, approvalReference: 'approval:unexpected'),
            $this->evidence($holdId, $version, overlappingHoldsReviewed: null),
            $this->evidence($holdId, $version, overlappingHoldsReviewed: false),
            $this->evidence($holdId, $version, impactedRecordsReviewed: null),
            $this->evidence($holdId, $version, impactedRecordsReviewed: false),
            $this->evidence($holdId, $version, reason: null),
            $this->evidence($holdId, $version, reason: '   '),
            $this->evidence($holdId, $version, reason: "release\r\nforged-event"),
            $this->evidence($holdId, $version, reason: "release\0reason"),
            $this->evidence($holdId, $version, mandatoryAuditEvidenceReference: null),
            $this->evidence($holdId, $version, mandatoryAuditEvidenceReference: 'unsafe reference'),
        ];

        foreach ($incomplete as $evidence) {
            try {
                PreservationHoldLifecycle::planRelease(
                    $holdId,
                    $version,
                    PreservationHoldState::Active,
                    $evidence,
                );
                self::fail('Incomplete release evidence must not produce a release plan.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    #[Test]
    public function released_hold_cannot_be_reopened_or_released_again(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $holdId = CanonicalIdentifier::generate();
        PreservationHoldLifecycle::planRelease(
            $holdId,
            1,
            PreservationHoldState::Released,
            $this->evidence($holdId, 1),
        );
    }

    #[Test]
    public function release_evidence_cannot_be_reused_for_another_hold_or_version(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $evidence = $this->evidence($holdId, 4);

        foreach ([[CanonicalIdentifier::generate(), 4], [$holdId, 5]] as [$attemptHoldId, $version]) {
            try {
                PreservationHoldLifecycle::planRelease(
                    $attemptHoldId, $version, PreservationHoldState::Active, $evidence,
                );
                self::fail('Release evidence for another hold or version was reused.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function evidence(
        CanonicalIdentifier $holdId,
        int $version,
        ?bool $releaseAuthorityVerified = true,
        bool $approvalRequired = true,
        ?bool $approvalSatisfied = true,
        ?bool $impactedRecordsReviewed = true,
        ?bool $overlappingHoldsReviewed = true,
        ?string $reason = 'Verified release basis',
        ?string $approvalReference = 'approval:hold-release-1',
        ?string $mandatoryAuditEvidenceReference = 'audit:hold-release-1',
    ): PreservationHoldReleaseEvidence {
        return new PreservationHoldReleaseEvidence(
            $holdId,
            $version,
            $releaseAuthorityVerified,
            $approvalRequired,
            $approvalSatisfied,
            $impactedRecordsReviewed,
            $overlappingHoldsReviewed,
            $reason,
            $approvalReference,
            $mandatoryAuditEvidenceReference,
        );
    }

    private function reviewEvidence(
        CanonicalIdentifier $reviewId,
        CanonicalIdentifier $holdId,
        int $version,
        \DateTimeImmutable $reviewedAt,
        ?bool $holdActive,
        ?bool $reviewerAuthority,
        ?bool $lawfulPurpose,
        ?bool $scopeReviewed,
        ?bool $reviewDue,
        ?bool $auditAvailable,
        ?string $auditReference = 'audit:hold-review-1',
    ): PreservationHoldReviewEvidence {
        return new PreservationHoldReviewEvidence(
            $reviewId, $holdId, $version, $reviewedAt,
            $holdActive, $reviewerAuthority, $lawfulPurpose, $scopeReviewed, $reviewDue, $auditAvailable,
            $auditReference,
        );
    }

    /** @param array<string, mixed> $overrides */
    private function amendmentEvidence(
        CanonicalIdentifier $amendmentId,
        CanonicalIdentifier $holdId,
        int $version,
        PreservationHoldScope $previousScope,
        PreservationHoldScope $newScope,
        PreservationHoldScopeChange $change,
        string $reason,
        \DateTimeImmutable $effectiveAt,
        array $overrides = [],
    ): PreservationHoldAmendmentEvidence {
        $values = array_replace([
            'currentAuthorityVerified' => true,
            'activeHoldVerified' => true,
            'affectedRecordsReviewed' => true,
            'approvalRequired' => false,
            'applicableApprovalSatisfied' => null,
            'scopeContextAuthorized' => true,
            'changeClassificationVerified' => true,
            'broadeningBoundedAndJustified' => null,
            'mandatoryAuditAvailable' => true,
            'applicableApprovalReference' => null,
        ], $overrides);

        return new PreservationHoldAmendmentEvidence(
            $amendmentId, $holdId, $version, $previousScope, $newScope, $change, $reason, $effectiveAt,
            $values['currentAuthorityVerified'], $values['activeHoldVerified'], $values['affectedRecordsReviewed'],
            $values['approvalRequired'], $values['applicableApprovalSatisfied'], $values['scopeContextAuthorized'],
            $values['changeClassificationVerified'], $values['broadeningBoundedAndJustified'], $values['mandatoryAuditAvailable'],
            $values['applicableApprovalReference'],
        );
    }

    private function scope(PreservationHoldScopeKind $kind, string $reference): PreservationHoldScope
    {
        return new PreservationHoldScope(
            $kind, 'organization', $reference, PreservationHoldCoverageMode::FixedMembership,
        );
    }
}
