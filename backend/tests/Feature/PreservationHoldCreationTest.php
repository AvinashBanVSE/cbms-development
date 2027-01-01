<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\DataGovernance\PreservationHold;
use App\Domain\DataGovernance\PreservationHoldCoverageMode;
use App\Domain\DataGovernance\PreservationHoldCreationEvidence;
use App\Domain\DataGovernance\PreservationHoldScope;
use App\Domain\DataGovernance\PreservationHoldScopeKind;
use App\Domain\DataGovernance\PreservationHoldState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use Tests\TestCase;

final class PreservationHoldCreationTest extends TestCase
{
    public function test_ordinary_approved_fixed_scope_establishes_active_hold_without_granting_access(): void
    {
        $hold = $this->establish($this->fixedScope());

        self::assertSame(PreservationHoldState::Active, $hold->state);
        self::assertSame('case:case-1', $hold->caseReference);
        self::assertSame('audit:hold-create-1', $hold->mandatoryAuditEvidenceReference);
        self::assertSame('approval:hold-create-1', $hold->ordinaryApprovalReference);
    }

    public function test_dynamic_scope_requires_its_registered_coverage_contract(): void
    {
        $scope = new PreservationHoldScope(
            PreservationHoldScopeKind::Subject, 'organization', 'subject-1', PreservationHoldCoverageMode::RegisteredDynamic,
            'coverage:contract-1',
        );
        try {
            $this->establish($scope, ['registeredDynamicCoverageVerified' => null]);
            self::fail('Dynamic scope without resolved registered coverage became effective.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
        }
        self::assertSame(PreservationHoldState::Active, $this->establish($scope)->state);
    }

    public function test_urgent_protective_path_is_distinct_from_ordinary_approval(): void
    {
        $hold = $this->establish($this->fixedScope(), [
            'ordinaryApprovalSatisfied' => false,
            'urgentProtectiveContractVerified' => true,
        ]);

        self::assertSame(PreservationHoldState::Active, $hold->state);
        self::assertSame('protective:hold-fast-path-1', $hold->urgentProtectiveContractReference);
    }

    public function test_missing_authority_purpose_scope_approval_or_audit_fails_closed(): void
    {
        foreach ([
            ['actorAuthorityVerified' => null],
            ['lawfulPurposeVerified' => false],
            ['ordinaryApprovalSatisfied' => false, 'urgentProtectiveContractVerified' => false],
            ['crossContextAuthorizationRequired' => true, 'crossContextAuthorityVerified' => false],
            ['scopeIsBroad' => true, 'broadScopeJustifiedAndBounded' => null],
            ['reviewDateVerified' => null],
            ['mandatoryAuditAvailable' => false],
        ] as $overrides) {
            try {
                $this->establish($this->fixedScope(), $overrides);
                self::fail('A preservation hold became effective without complete verified evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
            }
        }
    }

    public function test_missing_or_malformed_mandatory_audit_reference_blocks_hold_creation(): void
    {
        foreach (['', "audit:\nunsafe", "audit:\xFFunsafe"] as $reference) {
            try {
                $this->establish($this->fixedScope(), [], $reference);
                self::fail('Missing or malformed mandatory hold audit reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
            }
        }
    }

    public function test_review_date_must_follow_effective_time_and_scope_rejects_unregistered_dynamic_mode(): void
    {
        $holdId = CanonicalIdentifier::generate();
        $effectiveAt = new DateTimeImmutable('2026-01-01');
        $reviewAt = new DateTimeImmutable('2026-01-01');
        $scope = $this->fixedScope();
        try {
            PreservationHold::establish(
                $holdId, 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
                $scope, $effectiveAt, $reviewAt, $this->evidence($holdId, $scope, $effectiveAt, $reviewAt),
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
        $holdId = CanonicalIdentifier::generate();
        $scope = $this->fixedScope();
        $effectiveAt = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $reviewAt = new DateTimeImmutable('2026-04-02T00:00:00Z');
        try {
            PreservationHold::establish(
                $holdId, 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
                $scope, $effectiveAt, $reviewAt, $this->evidence($holdId, $scope, $effectiveAt, $reviewAt),
            );
            self::fail('A review deadline beyond the initial ninety-day interval was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $overrides */
    private function establish(
        PreservationHoldScope $scope,
        array $overrides = [],
        string $auditReference = 'audit:hold-create-1',
    ): PreservationHold {
        $holdId = CanonicalIdentifier::generate();
        $effectiveAt = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $reviewAt = new DateTimeImmutable('2026-04-01T00:00:00Z');

        return PreservationHold::establish(
            $holdId, 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
            $scope, $effectiveAt, $reviewAt, $this->evidence($holdId, $scope, $effectiveAt, $reviewAt, $overrides, $auditReference),
        );
    }

    private function fixedScope(): PreservationHoldScope
    {
        return new PreservationHoldScope(
            PreservationHoldScopeKind::Record, 'organization', 'record-1', PreservationHoldCoverageMode::FixedMembership,
        );
    }

    /** @param array<string, mixed> $overrides */
    private function evidence(
        CanonicalIdentifier $holdId,
        PreservationHoldScope $scope,
        DateTimeImmutable $effectiveAt,
        DateTimeImmutable $reviewAt,
        array $overrides = [],
        string $auditReference = 'audit:hold-create-1',
    ): PreservationHoldCreationEvidence {
        $gates = array_replace(array_fill_keys([
            'actorAuthorityVerified', 'lawfulPurposeVerified', 'ordinaryApprovalSatisfied',
            'urgentProtectiveContractVerified', 'crossContextAuthorizationRequired', 'crossContextAuthorityVerified',
            'scopeIsBroad', 'broadScopeJustifiedAndBounded', 'registeredDynamicCoverageVerified',
            'reviewDateVerified', 'mandatoryAuditAvailable',
        ], true), [
            'urgentProtectiveContractVerified' => false,
            'crossContextAuthorizationRequired' => false,
            'scopeIsBroad' => false,
        ], $overrides);
        $ordinaryApprovalReference = $gates['ordinaryApprovalSatisfied'] === true
            ? ($overrides['ordinaryApprovalReference'] ?? 'approval:hold-create-1')
            : ($overrides['ordinaryApprovalReference'] ?? null);
        $urgentProtectiveContractReference = $gates['urgentProtectiveContractVerified'] === true
            ? ($overrides['urgentProtectiveContractReference'] ?? 'protective:hold-fast-path-1')
            : ($overrides['urgentProtectiveContractReference'] ?? null);

        return new PreservationHoldCreationEvidence(
            $holdId, 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
            $scope, $effectiveAt, $reviewAt,
            $gates['actorAuthorityVerified'], $gates['lawfulPurposeVerified'], $gates['ordinaryApprovalSatisfied'],
            $gates['urgentProtectiveContractVerified'], $gates['crossContextAuthorizationRequired'],
            $gates['crossContextAuthorityVerified'], $gates['scopeIsBroad'], $gates['broadScopeJustifiedAndBounded'],
            $gates['registeredDynamicCoverageVerified'], $gates['reviewDateVerified'], $gates['mandatoryAuditAvailable'],
            $auditReference,
            $ordinaryApprovalReference,
            $urgentProtectiveContractReference,
        );
    }
}
