<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\DataGovernance\DisposalEligibility;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Read-only impact facts for one exact record target; this object never registers work. */
final readonly class PermanentRecordDisposalImpactPreview
{
    /** @var list<string> */
    private const REQUIRED_GATES = [
        'exact_target', 'current_version', 'authority', 'approval', 'lawful_basis', 'retention_complete',
        'preservation_clear', 'hold_absent', 'dependencies_clear', 'copy_scope_verified',
        'archive_export_satisfied', 'method_qualified', 'audit_ready',
    ];

    /**
     * @param  list<string>  $copyInventoryReferences
     * @param  list<string>  $dependencyReferences
     * @param  list<string>  $currentPolicyVersionReferences
     * @param  list<string>  $applicableHoldVersionReferences
     * @param  list<string>  $revalidationEvidenceReferences
     * @param  array<string, bool|null>  $gateEvidence
     * @param  list<string>  $blockedGateKeys
     */
    private function __construct(
        public CanonicalIdentifier $operationId,
        public GovernanceWorkScope $scope,
        public string $targetReference,
        public ?int $expectedTargetVersion,
        public string $recordPurposeCode,
        public ?string $policyCode,
        public string $reasonReference,
        public array $copyInventoryReferences,
        public string $copyInventoryFingerprint,
        public array $dependencyReferences,
        public ?int $estimatedRecordCount,
        public ?int $estimatedBytes,
        public array $currentPolicyVersionReferences,
        public array $applicableHoldVersionReferences,
        public array $revalidationEvidenceReferences,
        public string $mandatoryAuditEvidenceReference,
        public array $gateEvidence,
        public array $blockedGateKeys,
        public bool $allGatesClear,
        public DateTimeImmutable $evaluatedAt,
        private string $previewFingerprint,
    ) {
        if (($expectedTargetVersion !== null && $expectedTargetVersion < 1)
            || ($estimatedRecordCount !== null && $estimatedRecordCount < 0)
            || ($estimatedBytes !== null && $estimatedBytes < 0)
            || preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/D', $recordPurposeCode) !== 1
            || ($policyCode !== null && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $policyCode) !== 1)
            || ! self::isReference($targetReference)
            || ! self::isReference($reasonReference)
            || ! self::isReference($mandatoryAuditEvidenceReference)
            || preg_match('/^[a-f0-9]{64}$/D', $copyInventoryFingerprint) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $previewFingerprint) !== 1) {
            throw new InvalidArgumentException('Permanent record disposal impact preview is unavailable.');
        }
        foreach ([
            $copyInventoryReferences,
            $dependencyReferences,
            $currentPolicyVersionReferences,
            $applicableHoldVersionReferences,
            $revalidationEvidenceReferences,
        ] as $references) {
            if (! self::areCanonicalReferences($references)) {
                throw new InvalidArgumentException('Permanent record disposal impact preview references are unavailable.');
            }
        }
    }

    /**
     * @param  list<string>  $copyInventoryReferences
     * @param  list<string>  $dependencyReferences
     * @param  list<string>  $currentPolicyVersionReferences
     * @param  list<string>  $applicableHoldVersionReferences
     * @param  list<string>  $revalidationEvidenceReferences
     * @param  array<array-key, mixed>  $gateEvidence
     */
    public static function assess(
        CanonicalIdentifier $operationId,
        bool $previewDisclosureAuthorized,
        GovernanceWorkScope $scope,
        string $targetReference,
        ?int $expectedTargetVersion,
        RecordPurpose $purpose,
        string $reasonReference,
        array $copyInventoryReferences,
        array $dependencyReferences,
        ?int $estimatedRecordCount,
        ?int $estimatedBytes,
        array $currentPolicyVersionReferences,
        array $applicableHoldVersionReferences,
        array $revalidationEvidenceReferences,
        string $mandatoryAuditEvidenceReference,
        DateTimeImmutable $evaluatedAt,
        array $gateEvidence,
    ): self {
        if (! $previewDisclosureAuthorized) {
            throw new InvalidArgumentException('Permanent record disposal impact preview is not authorized for disclosure.');
        }
        if ($scope->context !== 'main' && ! in_array($scope->context, $purpose->contexts, true)) {
            throw new InvalidArgumentException('Permanent record disposal impact preview is outside the registered context.');
        }
        foreach ($gateEvidence as $gate => $result) {
            if (! is_string($gate) || ! in_array($gate, self::REQUIRED_GATES, true)
                || (! is_bool($result) && $result !== null)) {
                throw new InvalidArgumentException('Permanent record disposal impact preview evidence is unavailable.');
            }
        }
        foreach ([
            $copyInventoryReferences,
            $dependencyReferences,
            $currentPolicyVersionReferences,
            $applicableHoldVersionReferences,
            $revalidationEvidenceReferences,
        ] as $references) {
            if (! self::areCanonicalReferences($references)) {
                throw new InvalidArgumentException('Permanent record disposal impact preview references are unavailable.');
            }
        }

        foreach (self::REQUIRED_GATES as $gate) {
            $gateEvidence[$gate] ??= null;
        }
        $canonicalEvidence = $gateEvidence;
        ksort($canonicalEvidence, SORT_STRING);
        $blocked = array_values(array_filter(
            self::REQUIRED_GATES,
            static fn (string $gate): bool => $gateEvidence[$gate] !== true,
        ));
        if ($purpose->policyCode === null || $purpose->disposalEligible === false) {
            $blocked[] = 'registered_purpose';
        }
        if ($expectedTargetVersion === null) {
            $blocked[] = 'target_version_reference';
        }
        if ($currentPolicyVersionReferences === []) {
            $blocked[] = 'policy_version_references';
        }
        sort($copyInventoryReferences, SORT_STRING);
        sort($dependencyReferences, SORT_STRING);
        sort($currentPolicyVersionReferences, SORT_STRING);
        sort($applicableHoldVersionReferences, SORT_STRING);
        sort($revalidationEvidenceReferences, SORT_STRING);
        $copyFingerprint = hash('sha256', json_encode($copyInventoryReferences, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $allGatesClear = DisposalEligibility::eligible($purpose, $gateEvidence)
            && $expectedTargetVersion !== null
            && $currentPolicyVersionReferences !== [];
        $fingerprint = hash('sha256', json_encode([
            $operationId->value,
            $scope->key(),
            $targetReference,
            $expectedTargetVersion,
            $purpose->code,
            $purpose->policyCode,
            $purpose->disposalEligible,
            $reasonReference,
            $copyFingerprint,
            $copyInventoryReferences,
            $dependencyReferences,
            $estimatedRecordCount,
            $estimatedBytes,
            $currentPolicyVersionReferences,
            $applicableHoldVersionReferences,
            $revalidationEvidenceReferences,
            $mandatoryAuditEvidenceReference,
            $canonicalEvidence,
            $evaluatedAt->format('Y-m-d\\TH:i:s.uP'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return new self(
            $operationId,
            $scope,
            $targetReference,
            $expectedTargetVersion,
            $purpose->code,
            $purpose->policyCode,
            $reasonReference,
            $copyInventoryReferences,
            $copyFingerprint,
            $dependencyReferences,
            $estimatedRecordCount,
            $estimatedBytes,
            $currentPolicyVersionReferences,
            $applicableHoldVersionReferences,
            $revalidationEvidenceReferences,
            $mandatoryAuditEvidenceReference,
            $canonicalEvidence,
            $blocked,
            $allGatesClear,
            $evaluatedAt,
            $fingerprint,
        );
    }

    public function fingerprint(): string
    {
        return $this->previewFingerprint;
    }

    private static function isReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }

    /** @param array<array-key, mixed> $references */
    private static function areCanonicalReferences(array $references): bool
    {
        if (! array_is_list($references)) {
            return false;
        }
        $seen = [];
        foreach ($references as $reference) {
            if (! is_string($reference) || ! self::isReference($reference) || isset($seen[$reference])) {
                return false;
            }
            $seen[$reference] = true;
        }

        return true;
    }
}
