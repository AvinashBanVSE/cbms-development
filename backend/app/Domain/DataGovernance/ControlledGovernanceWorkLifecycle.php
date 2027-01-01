<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/**
 * Shared state transition contract for registered data-governance work kinds.
 * Group 13 13.11.R11-R22: no work-kind-specific lifecycle or inferred outcomes.
 */
final class ControlledGovernanceWorkLifecycle
{
    public static function planTransition(
        CanonicalIdentifier $workId,
        int $expectedVersion,
        ControlledGovernanceWorkState $current,
        ControlledGovernanceWorkState $next,
        ControlledGovernanceWorkTransitionEvidence $evidence,
    ): ControlledGovernanceWorkTransitionPlan {
        if ($expectedVersion < 1
            || ! $evidence->appliesTo($workId, $expectedVersion, $current, $next)
            || ! $evidence->currentAuthorityVerified
            || ! self::isAllowed($current, $next, $evidence)) {
            throw new InvalidArgumentException('Governance work transition is not eligible.');
        }

        return new ControlledGovernanceWorkTransitionPlan(
            $workId,
            $expectedVersion,
            $current,
            $next,
            $evidence->contextReference,
            $evidence->actorReference,
            $evidence->transitionedAt,
            $evidence->reasonReference,
            $evidence->correlationId,
            $evidence->authorizationEvidenceReference,
            $evidence->mandatoryAuditEvidenceReference,
        );
    }

    private static function isAllowed(
        ControlledGovernanceWorkState $from,
        ControlledGovernanceWorkState $to,
        ControlledGovernanceWorkTransitionEvidence $evidence,
    ): bool {
        if ($from === ControlledGovernanceWorkState::Pending && $to === ControlledGovernanceWorkState::Running) {
            return $evidence->currentOperationGatesPass === true
                && $evidence->atomicClaimAndFenceEstablished === true;
        }
        if ($from === ControlledGovernanceWorkState::Pending && $to === ControlledGovernanceWorkState::Cancelled) {
            return $evidence->cancellationAuthorized === true && $evidence->noUnaccountedExecution === true;
        }
        if ($from === ControlledGovernanceWorkState::Pending && $to === ControlledGovernanceWorkState::Expired) {
            return $evidence->validityExpired === true && $evidence->noUnaccountedExecution === true;
        }
        if ($from === ControlledGovernanceWorkState::Running && $to === ControlledGovernanceWorkState::Pending) {
            return $evidence->safeCheckpointEstablished === true
                && $evidence->priorEffectsAccountedFor === true
                && $evidence->recoveryEligible === true
                && $evidence->noDuplicateExternalEffect === true;
        }
        if ($from === ControlledGovernanceWorkState::Running && $to === ControlledGovernanceWorkState::AwaitingVerification) {
            return $evidence->materializedOrUncertainOutcomeExists === true;
        }
        if ($from === ControlledGovernanceWorkState::Running && $to === ControlledGovernanceWorkState::Cancelled) {
            return $evidence->safeStopEstablished === true
                && $evidence->cancellationAuthorized === true
                && $evidence->priorEffectsAccountedFor === true;
        }
        if ($from === ControlledGovernanceWorkState::Running && $to === ControlledGovernanceWorkState::Expired) {
            return $evidence->validityExpired === true
                && $evidence->safeStopEstablished === true
                && $evidence->priorEffectsAccountedFor === true;
        }
        if ($from === ControlledGovernanceWorkState::Running && $to === ControlledGovernanceWorkState::Failed) {
            return $evidence->definitiveFailure === true
                && $evidence->recoveryEligible === false
                && $evidence->priorEffectsAccountedFor === true;
        }
        if ($from === ControlledGovernanceWorkState::AwaitingVerification && $to === ControlledGovernanceWorkState::Pending) {
            return $evidence->outcomeReconciled === true
                && $evidence->priorEffectsAccountedFor === true
                && $evidence->recoveryEligible === true
                && $evidence->noDuplicateExternalEffect === true;
        }
        if ($from === ControlledGovernanceWorkState::AwaitingVerification && $to === ControlledGovernanceWorkState::Completed) {
            return $evidence->outcomeReconciled === true
                && $evidence->completionCriteriaVerified === true
                && $evidence->priorEffectsAccountedFor === true;
        }
        if ($from === ControlledGovernanceWorkState::AwaitingVerification && $to === ControlledGovernanceWorkState::Cancelled) {
            return $evidence->outcomeReconciled === true
                && $evidence->cancellationAuthorized === true
                && $evidence->priorEffectsAccountedFor === true;
        }
        if ($from === ControlledGovernanceWorkState::AwaitingVerification && $to === ControlledGovernanceWorkState::Expired) {
            return $evidence->outcomeReconciled === true
                && $evidence->validityExpired === true
                && $evidence->priorEffectsAccountedFor === true;
        }
        if ($from === ControlledGovernanceWorkState::AwaitingVerification && $to === ControlledGovernanceWorkState::Failed) {
            return $evidence->outcomeReconciled === true
                && $evidence->definitiveFailure === true
                && $evidence->recoveryEligible === false
                && $evidence->priorEffectsAccountedFor === true;
        }

        return false;
    }
}
