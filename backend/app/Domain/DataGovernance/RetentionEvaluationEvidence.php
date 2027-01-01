<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/**
 * Verified facts supplied by the owning policy, preservation and dependency readers.
 * Null means that the current fact is missing, stale or unresolved.
 */
final readonly class RetentionEvaluationEvidence
{
    public function __construct(
        public string $contextReference,
        public string $recordTypeId,
        public ?bool $policyResolved,
        public ?bool $policyConflict,
        public ?PreservationHoldCoverage $holdCoverage,
        public ?bool $otherPreservationClear,
        public ?bool $reviewDue,
        public ?bool $retentionComplete,
        public ?bool $purposeEnded,
        public ?bool $dependenciesResolved,
        public ?string $policyResolutionFingerprint = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $contextReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $recordTypeId) !== 1
            || ($policyResolutionFingerprint !== null
                && preg_match('/^[a-f0-9]{64}$/D', $policyResolutionFingerprint) !== 1)) {
            throw new InvalidArgumentException('Retention evaluation evidence is unavailable.');
        }
    }

    public function appliesTo(string $contextReference, string $recordTypeId): bool
    {
        return $this->contextReference === $contextReference
            && $this->recordTypeId === $recordTypeId;
    }

    public function appliesToResolvedPolicies(RetentionPolicyResolution $resolution): bool
    {
        return $resolution->outcome === RetentionPolicyResolutionOutcome::Resolved
            && $this->policyResolutionFingerprint !== null
            && hash_equals($resolution->fingerprint(), $this->policyResolutionFingerprint);
    }
}
