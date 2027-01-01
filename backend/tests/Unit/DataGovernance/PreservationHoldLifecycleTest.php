<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\PreservationHoldAmendmentEvidence;
use App\Domain\DataGovernance\PreservationHoldCoverageMode;
use App\Domain\DataGovernance\PreservationHoldLifecycle;
use App\Domain\DataGovernance\PreservationHoldReleaseEvidence;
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
            new PreservationHoldAmendmentEvidence(true, true, true, false, null, true, true, null, true),
        );

        self::assertSame($amendmentId, $plan->amendmentId);
        self::assertSame($holdId, $plan->holdId);
        self::assertSame(3, $plan->expectedHoldVersion);
        self::assertSame($previousScope, $plan->previousScope);
        self::assertSame($scope, $plan->newScope);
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
                new PreservationHoldAmendmentEvidence(true, true, true, true, true, true, true, null, true),
            );
            self::fail('Broadening without bounded justification was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
        }

        try {
            PreservationHoldLifecycle::planScopeAmendment(
                $amendmentId, $holdId, 2, $previousScope, $scope, PreservationHoldScopeChange::Other, 'reason:changed',
                new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                new PreservationHoldAmendmentEvidence(null, true, true, true, true, true, true, true, true),
            );
            self::fail('An amendment without current authority was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
        }
    }

    public function test_scope_amendment_rejects_a_noop_and_requires_a_linked_distinct_identity(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $scope = new PreservationHoldScope(
            PreservationHoldScopeKind::Record, 'organization', 'record-1', PreservationHoldCoverageMode::FixedMembership,
        );

        try {
            PreservationHoldLifecycle::planScopeAmendment(
                CanonicalIdentifier::generate(), $holdId, 1, $scope, $scope, PreservationHoldScopeChange::Other,
                'reason:scope-review', new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                new PreservationHoldAmendmentEvidence(true, true, true, false, null, true, true, null, true),
            );
            self::fail('A no-op scope amendment was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
        }

        try {
            PreservationHoldLifecycle::planScopeAmendment(
                $holdId, $holdId, 1, $scope, new PreservationHoldScope(
                    PreservationHoldScopeKind::RecordSet, 'organization', 'record-set-1', PreservationHoldCoverageMode::FixedMembership,
                ), PreservationHoldScopeChange::Narrowing, 'reason:scope-review',
                new \DateTimeImmutable('2026-02-01T00:00:00Z'),
                new PreservationHoldAmendmentEvidence(true, true, true, false, null, true, true, null, true),
            );
            self::fail('An amendment sharing the hold identity was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope amendment is not eligible.', $exception->getMessage());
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
            $this->evidence(),
        );

        self::assertSame($holdId->value, $plan->holdId->value);
        self::assertSame(7, $plan->expectedVersion);
        self::assertSame(PreservationHoldState::Active, $plan->from);
        self::assertSame(PreservationHoldState::Released, $plan->to);
        self::assertSame('Verified release basis', $plan->reason);
    }

    #[Test]
    public function unresolved_or_missing_release_checks_fail_closed(): void
    {
        $incomplete = [
            $this->evidence(releaseAuthorityVerified: null),
            $this->evidence(releaseAuthorityVerified: false),
            $this->evidence(approvalSatisfied: null),
            $this->evidence(approvalSatisfied: false),
            $this->evidence(overlappingHoldsReviewed: null),
            $this->evidence(overlappingHoldsReviewed: false),
            $this->evidence(reason: null),
            $this->evidence(reason: '   '),
        ];

        foreach ($incomplete as $evidence) {
            try {
                PreservationHoldLifecycle::planRelease(
                    CanonicalIdentifier::generate(),
                    1,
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

        PreservationHoldLifecycle::planRelease(
            CanonicalIdentifier::generate(),
            1,
            PreservationHoldState::Released,
            $this->evidence(),
        );
    }

    private function evidence(
        ?bool $releaseAuthorityVerified = true,
        ?bool $approvalSatisfied = true,
        ?bool $overlappingHoldsReviewed = true,
        ?string $reason = 'Verified release basis',
    ): PreservationHoldReleaseEvidence {
        return new PreservationHoldReleaseEvidence(
            $releaseAuthorityVerified,
            $approvalSatisfied,
            $overlappingHoldsReviewed,
            $reason,
        );
    }
}
