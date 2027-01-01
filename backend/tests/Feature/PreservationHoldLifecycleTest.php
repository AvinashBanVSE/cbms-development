<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\DataGovernance\PreservationHoldLifecycle;
use App\Domain\DataGovernance\PreservationHoldReleaseEvidence;
use App\Domain\DataGovernance\PreservationHoldState;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PreservationHoldLifecycleTest extends TestCase
{
    #[Test]
    public function active_hold_release_requires_authority_approval_and_both_impact_reviews(): void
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
    }

    #[Test]
    public function release_without_a_configured_approval_requirement_still_requires_other_safeguards(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $evidence = $this->evidence(
            $holdId, 7, approvalRequired: false, approvalSatisfied: null, approvalReference: null,
        );

        $plan = PreservationHoldLifecycle::planRelease(
            $holdId,
            7,
            PreservationHoldState::Active,
            $evidence,
        );

        self::assertSame(PreservationHoldState::Released, $plan->to);
    }

    #[Test]
    public function configured_approval_requirement_fails_closed_when_unresolved(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $holdId = CanonicalIdentifier::generate();
        PreservationHoldLifecycle::planRelease(
            $holdId,
            7,
            PreservationHoldState::Active,
            $this->evidence($holdId, 7, approvalRequired: true, approvalSatisfied: null),
        );
    }

    #[Test]
    public function unresolved_or_missing_release_checks_fail_closed(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $incomplete = [
            $this->evidence($holdId, 1, releaseAuthorityVerified: null),
            $this->evidence($holdId, 1, releaseAuthorityVerified: false),
            $this->evidence($holdId, 1, approvalSatisfied: null),
            $this->evidence($holdId, 1, approvalSatisfied: false),
            $this->evidence($holdId, 1, impactedRecordsReviewed: null),
            $this->evidence($holdId, 1, impactedRecordsReviewed: false),
            $this->evidence($holdId, 1, overlappingHoldsReviewed: null),
            $this->evidence($holdId, 1, overlappingHoldsReviewed: false),
            $this->evidence($holdId, 1, reason: null),
            $this->evidence($holdId, 1, reason: '   '),
        ];

        foreach ($incomplete as $evidence) {
            try {
                PreservationHoldLifecycle::planRelease(
                    $holdId,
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
            $holdId = CanonicalIdentifier::generate(),
            1,
            PreservationHoldState::Released,
            $this->evidence($holdId, 1),
        );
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
        );
    }
}
