<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Existing recovery-plan references required by Group 13 13.09.R20. */
final readonly class BackupRecoveryOperationalPlanMetadata
{
    /**
     * @param  array<array-key, mixed>  $externalDependencyReferences
     * @param  array<array-key, mixed>  $safeSequenceReferences
     * @param  array<array-key, mixed>  $actualTestEvidenceReferences
     */
    public function __construct(
        public CanonicalIdentifier $planId,
        public string $scopeReference,
        public string $objectivesEvidenceReference,
        public string $accountableRoleReference,
        public string $incidentHandlingReference,
        public string $escalationReference,
        public string $recoveryPriorityReference,
        public array $externalDependencyReferences,
        public array $safeSequenceReferences,
        public string $verifiedRunbookReference,
        public array $actualTestEvidenceReferences,
    ) {
        if (! self::isSafeRequiredReference($scopeReference)
            || ! self::isSafeRequiredReference($objectivesEvidenceReference)
            || ! self::isSafeRequiredReference($accountableRoleReference)
            || ! self::isSafeRequiredReference($incidentHandlingReference)
            || ! self::isSafeRequiredReference($escalationReference)
            || ! self::isSafeRequiredReference($recoveryPriorityReference)
            || ! self::isSafeRequiredReference($verifiedRunbookReference)
            || ! self::isValidReferenceList($externalDependencyReferences, false)
            || ! self::isValidReferenceList($safeSequenceReferences, true)
            || ! self::isValidReferenceList($actualTestEvidenceReferences, true)) {
            throw new InvalidArgumentException('Backup recovery operational plan metadata is incomplete.');
        }
    }

    public function appliesTo(string $scopeReference, string $objectivesEvidenceReference): bool
    {
        return $this->scopeReference === $scopeReference
            && $this->objectivesEvidenceReference === $objectivesEvidenceReference;
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->planId->value,
            $this->scopeReference,
            $this->objectivesEvidenceReference,
            $this->accountableRoleReference,
            $this->incidentHandlingReference,
            $this->escalationReference,
            $this->recoveryPriorityReference,
            $this->externalDependencyReferences,
            $this->safeSequenceReferences,
            $this->verifiedRunbookReference,
            $this->actualTestEvidenceReferences,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return trim($reference) !== '' && preg_match('/\p{Cc}/u', $reference) === 0;
    }

    /** @param array<array-key, mixed> $references */
    private static function isValidReferenceList(array $references, bool $required): bool
    {
        if (! array_is_list($references) || ($required && $references === [])) {
            return false;
        }

        $seen = [];
        foreach ($references as $reference) {
            if (! is_string($reference) || ! self::isSafeRequiredReference($reference) || isset($seen[$reference])) {
                return false;
            }
            $seen[$reference] = true;
        }

        return true;
    }
}
