<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\PreservationHold;
use App\Domain\DataGovernance\PreservationHoldCoverageMode;
use App\Domain\DataGovernance\PreservationHoldCreationEvidence;
use App\Domain\DataGovernance\PreservationHoldScope;
use App\Domain\DataGovernance\PreservationHoldScopeKind;
use App\Domain\DataGovernance\PreservationHoldState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PreservationHoldCreationTest extends TestCase
{
    public function test_ordinary_approved_fixed_scope_establishes_active_hold_without_granting_access(): void
    {
        $scope = new PreservationHoldScope(
            PreservationHoldScopeKind::RecordSet, 'organization', 'record-set-1', PreservationHoldCoverageMode::FixedMembership,
        );
        $hold = PreservationHold::establish(
            CanonicalIdentifier::generate(), 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
            $scope, new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-04-01T00:00:00Z'),
            $this->evidence(ordinaryApproval: true),
        );

        self::assertSame(PreservationHoldState::Active, $hold->state);
        self::assertSame($scope, $hold->scope);
        self::assertSame('case:case-1', $hold->caseReference);
    }

    public function test_registered_dynamic_scope_requires_its_exact_coverage_contract(): void
    {
        $scope = new PreservationHoldScope(
            PreservationHoldScopeKind::Subject, 'organization', 'subject-1', PreservationHoldCoverageMode::RegisteredDynamic,
            'coverage:contract-1',
        );
        try {
            $this->establish($scope, $this->evidence(dynamicCoverage: null));
            self::fail('Dynamic scope without resolved registered coverage became effective.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
        }
        self::assertSame(PreservationHoldState::Active, $this->establish($scope, $this->evidence())->state);
    }

    public function test_urgent_protective_path_is_distinct_from_ordinary_approval(): void
    {
        $hold = $this->establish(
            $this->fixedScope(),
            $this->evidence(ordinaryApproval: false, urgentProtection: true),
        );
        self::assertSame(PreservationHoldState::Active, $hold->state);
    }

    public function test_missing_authority_purpose_scope_approval_or_audit_fails_closed(): void
    {
        foreach ([
            $this->evidence(actorAuthority: null),
            $this->evidence(lawfulPurpose: false),
            $this->evidence(ordinaryApproval: false, urgentProtection: false),
            $this->evidence(crossContextRequired: true, crossContextAuthority: false),
            $this->evidence(scopeBroad: true, broadScope: null),
            $this->evidence(reviewDate: null),
            $this->evidence(audit: false),
        ] as $evidence) {
            try {
                $this->establish($this->fixedScope(), $evidence);
                self::fail('A preservation hold became effective without complete verified evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
            }
        }
    }

    public function test_review_date_must_follow_effective_time_and_scope_rejects_unregistered_dynamic_mode(): void
    {
        try {
            PreservationHold::establish(
                CanonicalIdentifier::generate(), 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
                $this->fixedScope(), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-01'), $this->evidence(),
            );
            self::fail('A nonfuture review date was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
        }

        try {
            new PreservationHoldScope(
                PreservationHoldScopeKind::Subject, 'organization', 'subject-1', PreservationHoldCoverageMode::RegisteredDynamic,
            );
            self::fail('Unregistered dynamic coverage was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold scope unavailable.', $exception->getMessage());
        }
    }

    public function test_review_deadline_cannot_exceed_the_initial_ninety_day_interval(): void
    {
        try {
            PreservationHold::establish(
                CanonicalIdentifier::generate(), 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
                $this->fixedScope(), new DateTimeImmutable('2026-01-01T00:00:00Z'),
                new DateTimeImmutable('2026-04-02T00:00:00Z'), $this->evidence(),
            );
            self::fail('A review deadline beyond the initial ninety-day interval was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
        }
    }

    private function establish(PreservationHoldScope $scope, PreservationHoldCreationEvidence $evidence): PreservationHold
    {
        return PreservationHold::establish(
            CanonicalIdentifier::generate(), 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
            $scope, new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-04-01T00:00:00Z'), $evidence,
        );
    }

    private function fixedScope(): PreservationHoldScope
    {
        return new PreservationHoldScope(
            PreservationHoldScopeKind::Record, 'organization', 'record-1', PreservationHoldCoverageMode::FixedMembership,
        );
    }

    private function evidence(
        ?bool $actorAuthority = true,
        ?bool $lawfulPurpose = true,
        ?bool $ordinaryApproval = true,
        ?bool $urgentProtection = false,
        bool $crossContextRequired = false,
        ?bool $crossContextAuthority = true,
        bool $scopeBroad = false,
        ?bool $broadScope = true,
        ?bool $dynamicCoverage = true,
        ?bool $reviewDate = true,
        ?bool $audit = true,
    ): PreservationHoldCreationEvidence {
        return new PreservationHoldCreationEvidence(
            $actorAuthority, $lawfulPurpose, $ordinaryApproval, $urgentProtection, $crossContextRequired,
            $crossContextAuthority, $scopeBroad, $broadScope, $dynamicCoverage, $reviewDate, $audit,
        );
    }
}
