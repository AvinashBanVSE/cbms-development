<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Exact transition evidence; unknown facts remain false or null and fail closed. */
final readonly class ControlledGovernanceWorkTransitionEvidence
{
    public function __construct(
        public CanonicalIdentifier $workId,
        public int $expectedVersion,
        public ControlledGovernanceWorkState $from,
        public ControlledGovernanceWorkState $to,
        public string $contextReference,
        public string $actorReference,
        public DateTimeImmutable $transitionedAt,
        public string $reasonReference,
        public CanonicalIdentifier $correlationId,
        public string $authorizationEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public ?bool $currentAuthorityVerified = null,
        public ?bool $currentOperationGatesPass = null,
        public ?bool $atomicClaimAndFenceEstablished = null,
        public ?bool $safeCheckpointEstablished = null,
        public ?bool $priorEffectsAccountedFor = null,
        public ?bool $noUnaccountedExecution = null,
        public ?bool $recoveryEligible = null,
        public ?bool $noDuplicateExternalEffect = null,
        public ?bool $materializedOrUncertainOutcomeExists = null,
        public ?bool $safeStopEstablished = null,
        public ?bool $cancellationAuthorized = null,
        public ?bool $validityExpired = null,
        public ?bool $outcomeReconciled = null,
        public ?bool $completionCriteriaVerified = null,
        public ?bool $definitiveFailure = null,
    ) {
        if ($expectedVersion < 1) {
            throw new InvalidArgumentException('Governance work transition evidence unavailable.');
        }

        foreach ([$contextReference, $actorReference, $reasonReference,
            $authorizationEvidenceReference, $mandatoryAuditEvidenceReference] as $reference) {
            if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Governance work transition evidence unavailable.');
            }
        }
    }

    public function appliesTo(
        CanonicalIdentifier $workId,
        int $expectedVersion,
        ControlledGovernanceWorkState $from,
        ControlledGovernanceWorkState $to,
    ): bool {
        return $this->workId->value === $workId->value
            && $this->expectedVersion === $expectedVersion
            && $this->from === $from
            && $this->to === $to;
    }
}
