<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\DataGovernance\ControlledGovernanceWorkLifecycle;
use App\Domain\DataGovernance\ControlledGovernanceWorkState as State;
use App\Domain\DataGovernance\ControlledGovernanceWorkTransitionEvidence as Evidence;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class ControlledGovernanceWorkLifecycleTest extends TestCase
{
    #[Test]
    public function a_running_transition_preserves_bound_actor_context_reason_and_audit_evidence(): void
    {
        $workId = CanonicalIdentifier::generate();
        $evidence = new Evidence(
            $workId,
            3,
            State::Pending,
            State::Running,
            'context:governance-work',
            'actor:owner-1',
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
            'reason:governance-work-transition',
            CanonicalIdentifier::generate(),
            'approval:governance-work-transition',
            'audit:governance-work-transition',
            true,
            true,
            true,
        );

        $plan = ControlledGovernanceWorkLifecycle::planTransition($workId, 3, State::Pending, State::Running, $evidence);

        self::assertSame($workId, $plan->workId);
        self::assertSame('context:governance-work', $plan->contextReference);
        self::assertSame('actor:owner-1', $plan->actorReference);
        self::assertSame('reason:governance-work-transition', $plan->reasonReference);
        self::assertSame('audit:governance-work-transition', $plan->mandatoryAuditEvidenceReference);
    }

    #[Test]
    public function evidence_bound_to_a_different_work_version_or_transition_is_rejected(): void
    {
        $workId = CanonicalIdentifier::generate();
        $evidence = new Evidence(
            $workId,
            3,
            State::Pending,
            State::Running,
            'context:governance-work',
            'actor:owner-1',
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
            'reason:governance-work-transition',
            CanonicalIdentifier::generate(),
            'approval:governance-work-transition',
            'audit:governance-work-transition',
            true,
            true,
            true,
        );

        foreach ([
            [CanonicalIdentifier::generate(), 3, State::Pending, State::Running],
            [$workId, 4, State::Pending, State::Running],
            [$workId, 3, State::Pending, State::Expired],
        ] as [$attemptId, $version, $from, $to]) {
            try {
                ControlledGovernanceWorkLifecycle::planTransition($attemptId, $version, $from, $to, $evidence);
                self::fail('Governance transition evidence was reused outside its exact binding.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Governance work transition is not eligible.', $exception->getMessage());
            }
        }
    }
}
