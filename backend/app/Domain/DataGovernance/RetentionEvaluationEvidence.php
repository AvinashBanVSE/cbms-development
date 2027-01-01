<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/**
 * Verified facts supplied by the owning policy, preservation and dependency readers.
 * Null means that the current fact is missing, stale or unresolved.
 *
 * @property-read list<RetentionPolicyEffectiveVersionBinding>|null $effectivePolicyVersions
 */
final readonly class RetentionEvaluationEvidence
{
    /** @param array<array-key, mixed>|null $effectivePolicyVersions */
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
        public ?array $effectivePolicyVersions = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $contextReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $recordTypeId) !== 1
            || ($policyResolutionFingerprint !== null
                && preg_match('/^[a-f0-9]{64}$/D', $policyResolutionFingerprint) !== 1)
            || ($effectivePolicyVersions !== null
                && (! array_is_list($effectivePolicyVersions)
                    || array_filter(
                        $effectivePolicyVersions,
                        static fn (mixed $binding): bool => ! $binding instanceof RetentionPolicyEffectiveVersionBinding,
                    ) !== []))) {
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
            && hash_equals($resolution->fingerprint(), $this->policyResolutionFingerprint)
            && $this->hasExactEffectiveVersions($resolution);
    }

    private function hasExactEffectiveVersions(RetentionPolicyResolution $resolution): bool
    {
        if ($this->effectivePolicyVersions === null || count($this->effectivePolicyVersions) !== count($resolution->definitions)) {
            return false;
        }

        $remaining = $this->effectivePolicyVersions;
        foreach ($resolution->definitions as $definition) {
            $matches = array_values(array_filter(
                $remaining,
                static fn (RetentionPolicyEffectiveVersionBinding $binding): bool => $binding->definitionId->value
                    === $definition->definitionId->value,
            ));
            if (count($matches) !== 1 || ! $matches[0]->appliesTo($definition)) {
                return false;
            }
            $remaining = array_values(array_filter(
                $remaining,
                static fn (RetentionPolicyEffectiveVersionBinding $binding): bool => $binding->definitionId->value
                    !== $definition->definitionId->value,
            ));
        }

        return $remaining === [];
    }
}
