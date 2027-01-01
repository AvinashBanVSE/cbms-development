<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWorkLifecycle;
use App\Domain\DataGovernance\ControlledGovernanceWorkState as State;
use App\Domain\DataGovernance\ControlledGovernanceWorkTransitionEvidence as Evidence;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ControlledGovernanceWorkLifecycleTest extends TestCase
{
    public function test_exact_thirteen_transitions_are_admitted_with_transition_specific_evidence(): void
    {
        $cases = [
            [State::Pending, State::Running, new Evidence(currentAuthorityVerified: true, currentOperationGatesPass: true, atomicClaimAndFenceEstablished: true)],
            [State::Pending, State::Cancelled, new Evidence(currentAuthorityVerified: true, cancellationAuthorized: true, noUnaccountedExecution: true)],
            [State::Pending, State::Expired, new Evidence(currentAuthorityVerified: true, validityExpired: true, noUnaccountedExecution: true)],
            [State::Running, State::Pending, new Evidence(currentAuthorityVerified: true, safeCheckpointEstablished: true, priorEffectsAccountedFor: true, recoveryEligible: true, noDuplicateExternalEffect: true)],
            [State::Running, State::AwaitingVerification, new Evidence(currentAuthorityVerified: true, materializedOrUncertainOutcomeExists: true)],
            [State::Running, State::Cancelled, new Evidence(currentAuthorityVerified: true, safeStopEstablished: true, cancellationAuthorized: true, priorEffectsAccountedFor: true)],
            [State::Running, State::Expired, new Evidence(currentAuthorityVerified: true, validityExpired: true, safeStopEstablished: true, priorEffectsAccountedFor: true)],
            [State::Running, State::Failed, new Evidence(currentAuthorityVerified: true, definitiveFailure: true, recoveryEligible: false, priorEffectsAccountedFor: true)],
            [State::AwaitingVerification, State::Pending, new Evidence(currentAuthorityVerified: true, outcomeReconciled: true, priorEffectsAccountedFor: true, recoveryEligible: true, noDuplicateExternalEffect: true)],
            [State::AwaitingVerification, State::Completed, new Evidence(currentAuthorityVerified: true, outcomeReconciled: true, completionCriteriaVerified: true, priorEffectsAccountedFor: true)],
            [State::AwaitingVerification, State::Cancelled, new Evidence(currentAuthorityVerified: true, outcomeReconciled: true, cancellationAuthorized: true, priorEffectsAccountedFor: true)],
            [State::AwaitingVerification, State::Expired, new Evidence(currentAuthorityVerified: true, outcomeReconciled: true, validityExpired: true, priorEffectsAccountedFor: true)],
            [State::AwaitingVerification, State::Failed, new Evidence(currentAuthorityVerified: true, outcomeReconciled: true, definitiveFailure: true, recoveryEligible: false, priorEffectsAccountedFor: true)],
        ];

        foreach ($cases as [$from, $to, $evidence]) {
            $workId = CanonicalIdentifier::generate();
            $plan = ControlledGovernanceWorkLifecycle::planTransition($workId, 3, $from, $to, $evidence);
            self::assertSame($workId, $plan->workId);
            self::assertSame(3, $plan->expectedVersion);
            self::assertSame($from, $plan->from);
            self::assertSame($to, $plan->to);
        }
        self::assertCount(13, $cases);
    }

    public function test_terminal_states_cannot_reopen_and_running_cannot_skip_verification(): void
    {
        $forbidden = [
            [State::Running, State::Completed],
            [State::Completed, State::Pending],
            [State::Cancelled, State::Running],
            [State::Expired, State::Pending],
            [State::Failed, State::Running],
        ];
        foreach ($forbidden as [$from, $to]) {
            $this->assertRejected($from, $to, new Evidence(currentAuthorityVerified: true));
        }
    }

    public function test_unknown_authority_outcome_or_transition_gate_fails_closed(): void
    {
        $this->assertRejected(State::Pending, State::Running,
            new Evidence(currentAuthorityVerified: null, currentOperationGatesPass: true, atomicClaimAndFenceEstablished: true));
        $this->assertRejected(State::Pending, State::Running,
            new Evidence(currentAuthorityVerified: true, currentOperationGatesPass: true, atomicClaimAndFenceEstablished: null));
        $this->assertRejected(State::AwaitingVerification, State::Completed,
            new Evidence(currentAuthorityVerified: true, outcomeReconciled: false, completionCriteriaVerified: true, priorEffectsAccountedFor: true));
        $this->assertRejected(State::Running, State::Failed,
            new Evidence(currentAuthorityVerified: true, definitiveFailure: true, recoveryEligible: null, priorEffectsAccountedFor: true));
        $this->assertRejected(State::Pending, State::Expired,
            new Evidence(currentAuthorityVerified: true, validityExpired: true, noUnaccountedExecution: null));
    }

    public function test_expected_version_must_be_positive(): void
    {
        try {
            ControlledGovernanceWorkLifecycle::planTransition(
                CanonicalIdentifier::generate(), 0, State::Pending, State::Running,
                new Evidence(currentAuthorityVerified: true, currentOperationGatesPass: true, atomicClaimAndFenceEstablished: true),
            );
            self::fail('A transition without an expected version was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Governance work transition is not eligible.', $exception->getMessage());
        }
    }

    private function assertRejected(State $from, State $to, Evidence $evidence): void
    {
        try {
            ControlledGovernanceWorkLifecycle::planTransition(
                CanonicalIdentifier::generate(), 1, $from, $to, $evidence,
            );
            self::fail("Forbidden transition {$from->value} -> {$to->value} was accepted.");
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Governance work transition is not eligible.', $exception->getMessage());
        }
    }
}
