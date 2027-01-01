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
        $holdId = CanonicalIdentifier::generate();
        $effectiveAt = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $reviewAt = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $hold = PreservationHold::establish(
            $holdId, 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
            $scope, $effectiveAt, $reviewAt,
            $this->evidence($holdId, $scope, $effectiveAt, $reviewAt, ordinaryApproval: true),
        );

        self::assertSame(PreservationHoldState::Active, $hold->state);
        self::assertSame($scope, $hold->scope);
        self::assertSame('case:case-1', $hold->caseReference);
        self::assertSame('audit:hold-create-1', $hold->mandatoryAuditEvidenceReference);
        self::assertSame('approval:hold-create-1', $hold->ordinaryApprovalReference);
        self::assertNull($hold->urgentProtectiveContractReference);
    }

    public function test_registered_dynamic_scope_requires_its_exact_coverage_contract(): void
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
        $hold = $this->establish(
            $this->fixedScope(),
            ['ordinaryApprovalSatisfied' => false, 'urgentProtectiveContractVerified' => true],
        );
        self::assertSame(PreservationHoldState::Active, $hold->state);
        self::assertNull($hold->ordinaryApprovalReference);
        self::assertSame('protective:hold-fast-path-1', $hold->urgentProtectiveContractReference);
    }

    public function test_missing_authority_purpose_scope_approval_or_audit_fails_closed(): void
    {
        foreach ([
            ['actorAuthorityVerified' => null],
            ['lawfulPurposeVerified' => false],
            ['ordinaryApprovalSatisfied' => false, 'urgentProtectiveContractVerified' => false],
            ['ordinaryApprovalReference' => null],
            ['urgentProtectiveContractReference' => 'protective:unexpected'],
            ['crossContextAuthorizationRequired' => true, 'crossContextAuthorityVerified' => false],
            ['scopeIsBroad' => true, 'broadScopeJustifiedAndBounded' => null],
            ['reviewDateVerified' => null],
            ['mandatoryAuditAvailable' => false],
        ] as $evidence) {
            try {
                $this->establish($this->fixedScope(), $evidence);
                self::fail('A preservation hold became effective without complete verified evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
            }
        }
    }

    public function test_creation_evidence_cannot_be_reused_for_another_hold_request(): void
    {
        $scope = $this->fixedScope();
        $holdId = CanonicalIdentifier::generate();
        $effectiveAt = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $reviewAt = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $evidence = $this->evidence($holdId, $scope, $effectiveAt, $reviewAt);

        try {
            PreservationHold::establish(
                CanonicalIdentifier::generate(), 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in',
                $scope, $effectiveAt, $reviewAt, $evidence,
            );
            self::fail('Evidence for another preservation hold request was reused.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
        }
    }

    public function test_missing_or_malformed_mandatory_audit_reference_blocks_hold_creation(): void
    {
        foreach (['', "audit:\nunsafe", "audit:\xFFunsafe"] as $reference) {
            try {
                $this->establish($this->fixedScope(), [], auditReference: $reference);
                self::fail('Missing or malformed mandatory hold audit reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Preservation hold is not eligible to become effective.', $exception->getMessage());
            }
        }
    }

    public function test_review_date_must_follow_effective_time_and_scope_rejects_unregistered_dynamic_mode(): void
    {
        $scope = $this->fixedScope();
        $holdId = CanonicalIdentifier::generate();
        $effectiveAt = new DateTimeImmutable('2026-01-01');
        $reviewAt = new DateTimeImmutable('2026-01-01');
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
        $scope = $this->fixedScope();
        $holdId = CanonicalIdentifier::generate();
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
            $scope, $effectiveAt, $reviewAt,
            $this->evidence($holdId, $scope, $effectiveAt, $reviewAt, $overrides, auditReference: $auditReference),
        );
    }

    private function fixedScope(): PreservationHoldScope
    {
        return new PreservationHoldScope(
            PreservationHoldScopeKind::Record, 'organization', 'record-1', PreservationHoldCoverageMode::FixedMembership,
        );
    }

    private function evidence(
        CanonicalIdentifier $holdId,
        PreservationHoldScope $scope,
        DateTimeImmutable $effectiveAt,
        DateTimeImmutable $reviewAt,
        array $overrides = [],
        ?bool $ordinaryApproval = true,
        ?bool $urgentProtection = false,
        bool $crossContextRequired = false,
        ?bool $crossContextAuthority = true,
        bool $scopeBroad = false,
        ?bool $broadScope = true,
        ?bool $dynamicCoverage = true,
        ?bool $reviewDate = true,
        ?bool $audit = true,
        string $auditReference = 'audit:hold-create-1',
    ): PreservationHoldCreationEvidence {
        $values = [
            'actorAuthorityVerified' => true,
            'lawfulPurposeVerified' => true,
            'ordinaryApprovalSatisfied' => $ordinaryApproval,
            'urgentProtectiveContractVerified' => $urgentProtection,
            'crossContextAuthorizationRequired' => $crossContextRequired,
            'crossContextAuthorityVerified' => $crossContextAuthority,
            'scopeIsBroad' => $scopeBroad,
            'broadScopeJustifiedAndBounded' => $broadScope,
            'registeredDynamicCoverageVerified' => $dynamicCoverage,
            'reviewDateVerified' => $reviewDate,
            'mandatoryAuditAvailable' => $audit,
            'ordinaryApprovalReference' => $ordinaryApproval === true ? 'approval:hold-create-1' : null,
            'urgentProtectiveContractReference' => $urgentProtection === true ? 'protective:hold-fast-path-1' : null,
        ];
        $values = array_replace($values, $overrides);
        if (! array_key_exists('ordinaryApprovalReference', $overrides)) {
            $values['ordinaryApprovalReference'] = $values['ordinaryApprovalSatisfied'] === true
                ? 'approval:hold-create-1'
                : null;
        }
        if (! array_key_exists('urgentProtectiveContractReference', $overrides)) {
            $values['urgentProtectiveContractReference'] = $values['urgentProtectiveContractVerified'] === true
                ? 'protective:hold-fast-path-1'
                : null;
        }

        return new PreservationHoldCreationEvidence(
            $holdId, 'case:case-1', 'reason:dispute', 'purpose:preservation', 'jurisdiction:in', $scope,
            $effectiveAt, $reviewAt,
            $values['actorAuthorityVerified'], $values['lawfulPurposeVerified'],
            $values['ordinaryApprovalSatisfied'], $values['urgentProtectiveContractVerified'],
            $values['crossContextAuthorizationRequired'], $values['crossContextAuthorityVerified'],
            $values['scopeIsBroad'], $values['broadScopeJustifiedAndBounded'],
            $values['registeredDynamicCoverageVerified'], $values['reviewDateVerified'], $values['mandatoryAuditAvailable'],
            $auditReference,
            $values['ordinaryApprovalReference'], $values['urgentProtectiveContractReference'],
        );
    }
}
