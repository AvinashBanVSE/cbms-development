<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\DataGovernance\DisposalEligibility;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Exact, read-only eligibility snapshot for one registered record disposal target. */
final readonly class PermanentRecordDisposalPlan
{
    /**
     * @param  list<string>  $currentPolicyVersionReferences
     * @param  list<string>  $revalidationEvidenceReferences
     * @param  list<string>  $copyInventoryReferences
     * @param  list<string>  $dependencyReferences
     */
    private function __construct(
        public CanonicalIdentifier $operationId,
        public GovernanceWorkScope $scope,
        public string $targetReference,
        public int $expectedTargetVersion,
        public string $recordPurposeCode,
        public string $policyCode,
        public string $reasonReference,
        public DateTimeImmutable $sourceCutoff,
        public string $copyInventoryFingerprint,
        public array $copyInventoryReferences,
        public array $dependencyReferences,
        public int $estimatedRecordCount,
        public int $estimatedBytes,
        public array $currentPolicyVersionReferences,
        public array $revalidationEvidenceReferences,
        public string $mandatoryAuditEvidenceReference,
        public string $disposalEvidenceFingerprint,
        public DateTimeImmutable $evaluatedAt,
    ) {
        if ($expectedTargetVersion < 1
            || $sourceCutoff > $evaluatedAt
            || preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $recordPurposeCode) !== 1
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $policyCode) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $targetReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reasonReference) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $copyInventoryFingerprint) !== 1
            || $estimatedRecordCount < 1
            || $estimatedBytes < 0
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $mandatoryAuditEvidenceReference) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $disposalEvidenceFingerprint) !== 1
            || $currentPolicyVersionReferences === []
            || $revalidationEvidenceReferences === []) {
            throw new InvalidArgumentException('Permanent record disposal plan is unavailable.');
        }
        foreach ([
            $copyInventoryReferences,
            $dependencyReferences,
            $currentPolicyVersionReferences,
            $revalidationEvidenceReferences,
        ] as $references) {
            $sorted = $references;
            sort($sorted, SORT_STRING);
            if ($sorted !== $references) {
                throw new InvalidArgumentException('Permanent record disposal plan references are unavailable.');
            }
        }
        if ($copyInventoryReferences === []) {
            throw new InvalidArgumentException('Permanent record disposal plan references are unavailable.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $disposalEvidence
     * @param  list<string>  $currentPolicyVersionReferences
     * @param  list<string>  $revalidationEvidenceReferences
     * @param  list<string>  $copyInventoryReferences
     * @param  list<string>  $dependencyReferences
     */
    public static function prepare(
        CanonicalIdentifier $operationId,
        GovernanceWorkScope $scope,
        string $targetReference,
        int $expectedTargetVersion,
        RecordPurpose $purpose,
        string $reasonReference,
        DateTimeImmutable $sourceCutoff,
        array $copyInventoryReferences,
        array $dependencyReferences,
        int $estimatedRecordCount,
        int $estimatedBytes,
        array $currentPolicyVersionReferences,
        array $revalidationEvidenceReferences,
        string $mandatoryAuditEvidenceReference,
        DateTimeImmutable $evaluatedAt,
        array $disposalEvidence,
    ): self {
        if (! self::hasCanonicalReferences($copyInventoryReferences, false)
            || ! self::hasCanonicalReferences($dependencyReferences, true)
            || ! self::hasCanonicalReferences($currentPolicyVersionReferences, false)
            || ! self::hasCanonicalReferences($revalidationEvidenceReferences, false)) {
            throw new InvalidArgumentException('Permanent record disposal plan references are unavailable.');
        }
        foreach ($disposalEvidence as $gate => $result) {
            if (! is_string($gate) || (! is_bool($result) && $result !== null)) {
                throw new InvalidArgumentException('Permanent record disposal is not eligible.');
            }
        }
        if ($purpose->policyCode === null
            || ! in_array($scope->context, $purpose->contexts, true)
            || ! DisposalEligibility::eligible($purpose, $disposalEvidence)) {
            throw new InvalidArgumentException('Permanent record disposal is not eligible.');
        }

        $canonicalEvidence = $disposalEvidence;
        ksort($canonicalEvidence, SORT_STRING);
        $fingerprint = hash('sha256', json_encode($canonicalEvidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        sort($copyInventoryReferences, SORT_STRING);
        sort($dependencyReferences, SORT_STRING);
        sort($currentPolicyVersionReferences, SORT_STRING);
        sort($revalidationEvidenceReferences, SORT_STRING);
        $copyInventoryFingerprint = hash('sha256', json_encode(
            $copyInventoryReferences,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));

        return new self(
            $operationId,
            $scope,
            $targetReference,
            $expectedTargetVersion,
            $purpose->code,
            $purpose->policyCode,
            $reasonReference,
            $sourceCutoff,
            $copyInventoryFingerprint,
            $copyInventoryReferences,
            $dependencyReferences,
            $estimatedRecordCount,
            $estimatedBytes,
            $currentPolicyVersionReferences,
            $revalidationEvidenceReferences,
            $mandatoryAuditEvidenceReference,
            $fingerprint,
            $evaluatedAt,
        );
    }

    /** @param array<array-key, mixed> $references */
    private static function hasCanonicalReferences(array $references, bool $allowEmpty): bool
    {
        if (! array_is_list($references) || (! $allowEmpty && $references === [])) {
            return false;
        }

        $seen = [];
        foreach ($references as $reference) {
            if (! is_string($reference)
                || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1
                || isset($seen[$reference])) {
                return false;
            }
            $seen[$reference] = true;
        }

        return true;
    }

    /** Stable binding for immutable pending work; this plan performs no deletion. */
    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->operationId->value,
            $this->scope->key(),
            $this->targetReference,
            $this->expectedTargetVersion,
            $this->recordPurposeCode,
            $this->policyCode,
            $this->reasonReference,
            $this->sourceCutoff->format('Y-m-d\\TH:i:s.uP'),
            $this->copyInventoryFingerprint,
            $this->copyInventoryReferences,
            $this->dependencyReferences,
            $this->estimatedRecordCount,
            $this->estimatedBytes,
            $this->currentPolicyVersionReferences,
            $this->revalidationEvidenceReferences,
            $this->mandatoryAuditEvidenceReference,
            $this->disposalEvidenceFingerprint,
            $this->evaluatedAt->format('Y-m-d\\TH:i:s.uP'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** Stable immutable selection identity, excluding refreshed evaluation evidence and timestamps. */
    public function selectionFingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->operationId->value,
            $this->scope->key(),
            $this->targetReference,
            $this->expectedTargetVersion,
            $this->recordPurposeCode,
            $this->policyCode,
            $this->reasonReference,
            $this->sourceCutoff->format('Y-m-d\\TH:i:s.uP'),
            $this->copyInventoryFingerprint,
            $this->copyInventoryReferences,
            $this->dependencyReferences,
            $this->estimatedRecordCount,
            $this->estimatedBytes,
            $this->currentPolicyVersionReferences,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
