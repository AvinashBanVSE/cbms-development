<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWorkLifecycle;
use App\Domain\DataGovernance\ControlledGovernanceWorkState as State;
use App\Domain\DataGovernance\ControlledGovernanceWorkTransitionEvidence as Evidence;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ControlledGovernanceWorkLifecycleTest extends TestCase
{
    public function test_exact_thirteen_transitions_are_admitted_with_exactly_bound_evidence(): void
    {
        $cases = [
            [State::Pending, State::Running, ['currentOperationGatesPass' => true, 'atomicClaimAndFenceEstablished' => true]],
            [State::Pending, State::Cancelled, ['cancellationAuthorized' => true, 'noUnaccountedExecution' => true]],
            [State::Pending, State::Expired, ['validityExpired' => true, 'noUnaccountedExecution' => true]],
            [State::Running, State::Pending, ['safeCheckpointEstablished' => true, 'priorEffectsAccountedFor' => true, 'recoveryEligible' => true, 'noDuplicateExternalEffect' => true]],
            [State::Running, State::AwaitingVerification, ['materializedOrUncertainOutcomeExists' => true]],
            [State::Running, State::Cancelled, ['safeStopEstablished' => true, 'cancellationAuthorized' => true, 'priorEffectsAccountedFor' => true]],
            [State::Running, State::Expired, ['validityExpired' => true, 'safeStopEstablished' => true, 'priorEffectsAccountedFor' => true]],
            [State::Running, State::Failed, ['definitiveFailure' => true, 'recoveryEligible' => false, 'priorEffectsAccountedFor' => true]],
            [State::AwaitingVerification, State::Pending, ['outcomeReconciled' => true, 'priorEffectsAccountedFor' => true, 'recoveryEligible' => true, 'noDuplicateExternalEffect' => true]],
            [State::AwaitingVerification, State::Completed, ['outcomeReconciled' => true, 'completionCriteriaVerified' => true, 'priorEffectsAccountedFor' => true]],
            [State::AwaitingVerification, State::Cancelled, ['outcomeReconciled' => true, 'cancellationAuthorized' => true, 'priorEffectsAccountedFor' => true]],
            [State::AwaitingVerification, State::Expired, ['outcomeReconciled' => true, 'validityExpired' => true, 'priorEffectsAccountedFor' => true]],
            [State::AwaitingVerification, State::Failed, ['outcomeReconciled' => true, 'definitiveFailure' => true, 'recoveryEligible' => false, 'priorEffectsAccountedFor' => true]],
        ];

        foreach ($cases as [$from, $to, $gates]) {
            $workId = CanonicalIdentifier::generate();
            $plan = ControlledGovernanceWorkLifecycle::planTransition(
                $workId, 3, $from, $to, $this->evidence($workId, 3, $from, $to, $gates),
            );
            self::assertSame($workId, $plan->workId);
            self::assertSame(3, $plan->expectedVersion);
            self::assertSame($from, $plan->from);
            self::assertSame($to, $plan->to);
            self::assertSame('context:governance-work', $plan->contextReference);
            self::assertSame('audit:governance-work-transition', $plan->mandatoryAuditEvidenceReference);
        }

        self::assertCount(13, $cases);
    }

    public function test_terminal_states_cannot_reopen_and_running_cannot_skip_verification(): void
    {
        foreach ([
            [State::Running, State::Completed],
            [State::Completed, State::Pending],
            [State::Cancelled, State::Running],
            [State::Expired, State::Pending],
            [State::Failed, State::Running],
        ] as [$from, $to]) {
            $this->assertRejected($from, $to, []);
        }
    }

    public function test_unknown_authority_or_transition_gate_fails_closed(): void
    {
        $this->assertRejected(State::Pending, State::Running, ['currentAuthorityVerified' => null]);
        $this->assertRejected(State::Pending, State::Running, ['atomicClaimAndFenceEstablished' => null]);
        $this->assertRejected(State::AwaitingVerification, State::Completed,
            ['outcomeReconciled' => false, 'completionCriteriaVerified' => true, 'priorEffectsAccountedFor' => true]);
        $this->assertRejected(State::Running, State::Failed,
            ['definitiveFailure' => true, 'recoveryEligible' => null, 'priorEffectsAccountedFor' => true]);
        $this->assertRejected(State::Pending, State::Expired,
            ['validityExpired' => true, 'noUnaccountedExecution' => null]);
    }

    public function test_evidence_for_another_work_version_or_transition_cannot_be_reused(): void
    {
        $workId = CanonicalIdentifier::generate();
        $evidence = $this->evidence($workId, 3, State::Pending, State::Running,
            ['currentOperationGatesPass' => true, 'atomicClaimAndFenceEstablished' => true]);

        foreach ([
            [CanonicalIdentifier::generate(), 3, State::Pending, State::Running],
            [$workId, 4, State::Pending, State::Running],
            [$workId, 3, State::Pending, State::Expired],
        ] as [$attemptId, $version, $from, $to]) {
            $this->assertRejected($from, $to, ['currentOperationGatesPass' => true], $attemptId, $version, $evidence);
        }
    }

    public function test_expected_version_must_be_positive(): void
    {
        $workId = CanonicalIdentifier::generate();
        $evidence = $this->evidence($workId, 1, State::Pending, State::Running,
            ['currentOperationGatesPass' => true, 'atomicClaimAndFenceEstablished' => true]);
        $this->assertRejected(State::Pending, State::Running, [], $workId, 0, $evidence);
    }

    /** @param array<string, ?bool> $gates */
    private function evidence(
        CanonicalIdentifier $workId,
        int $version,
        State $from,
        State $to,
        array $gates,
    ): Evidence {
        return new Evidence(
            $workId,
            max(1, $version),
            $from,
            $to,
            'context:governance-work',
            'actor:owner-1',
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
            'reason:governance-work-transition',
            CanonicalIdentifier::generate(),
            'approval:governance-work-transition',
            'audit:governance-work-transition',
            array_key_exists('currentAuthorityVerified', $gates) ? $gates['currentAuthorityVerified'] : true,
            $gates['currentOperationGatesPass'] ?? null,
            $gates['atomicClaimAndFenceEstablished'] ?? null,
            $gates['safeCheckpointEstablished'] ?? null,
            $gates['priorEffectsAccountedFor'] ?? null,
            $gates['noUnaccountedExecution'] ?? null,
            $gates['recoveryEligible'] ?? null,
            $gates['noDuplicateExternalEffect'] ?? null,
            $gates['materializedOrUncertainOutcomeExists'] ?? null,
            $gates['safeStopEstablished'] ?? null,
            $gates['cancellationAuthorized'] ?? null,
            $gates['validityExpired'] ?? null,
            $gates['outcomeReconciled'] ?? null,
            $gates['completionCriteriaVerified'] ?? null,
            $gates['definitiveFailure'] ?? null,
        );
    }

    /** @param array<string, ?bool> $gates */
    private function assertRejected(
        State $from,
        State $to,
        array $gates,
        ?CanonicalIdentifier $workId = null,
        int $version = 1,
        ?Evidence $evidence = null,
    ): void {
        $workId ??= CanonicalIdentifier::generate();
        try {
            ControlledGovernanceWorkLifecycle::planTransition(
                $workId,
                $version,
                $from,
                $to,
                $evidence ?? $this->evidence($workId, $version, $from, $to, $gates),
            );
            self::fail('Forbidden or mismatched governance work transition was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Governance work transition is not eligible.', $exception->getMessage());
        }
    }
}
