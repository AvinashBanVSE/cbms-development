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
            $this->evidence(),
        );

        self::assertSame($holdId->value, $plan->holdId->value);
        self::assertSame(7, $plan->expectedVersion);
        self::assertSame(PreservationHoldState::Active, $plan->from);
        self::assertSame(PreservationHoldState::Released, $plan->to);
        self::assertSame('Verified release basis', $plan->reason);
    }

    #[Test]
    public function release_without_a_configured_approval_requirement_still_requires_other_safeguards(): void
    {
        $evidence = $this->evidence(approvalRequired: false, approvalSatisfied: null);

        $plan = PreservationHoldLifecycle::planRelease(
            CanonicalIdentifier::generate(),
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

        PreservationHoldLifecycle::planRelease(
            CanonicalIdentifier::generate(),
            7,
            PreservationHoldState::Active,
            $this->evidence(approvalRequired: true, approvalSatisfied: null),
        );
    }

    #[Test]
    public function unresolved_or_missing_release_checks_fail_closed(): void
    {
        $incomplete = [
            $this->evidence(releaseAuthorityVerified: null),
            $this->evidence(releaseAuthorityVerified: false),
            $this->evidence(approvalSatisfied: null),
            $this->evidence(approvalSatisfied: false),
            $this->evidence(impactedRecordsReviewed: null),
            $this->evidence(impactedRecordsReviewed: false),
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
        bool $approvalRequired = true,
        ?bool $approvalSatisfied = true,
        ?bool $impactedRecordsReviewed = true,
        ?bool $overlappingHoldsReviewed = true,
        ?string $reason = 'Verified release basis',
    ): PreservationHoldReleaseEvidence {
        return new PreservationHoldReleaseEvidence(
            $releaseAuthorityVerified,
            $approvalRequired,
            $approvalSatisfied,
            $impactedRecordsReviewed,
            $overlappingHoldsReviewed,
            $reason,
        );
    }
}
