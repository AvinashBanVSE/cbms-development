<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Scope-bound, reviewed RPO/RTO objectives required by Group 13 13.09.R05 and R20. */
final readonly class BackupRecoveryObjectives
{
    public function __construct(
        public string $scopeReference,
        public int $approvedRpoSeconds,
        public int $approvedRtoSeconds,
        public string $approvalEvidenceReference,
        public ?bool $serviceCriticalityReviewed,
        public ?bool $objectivesApproved,
    ) {}

    public function passesFor(string $scopeReference): bool
    {
        return self::isSafeRequiredText($this->scopeReference)
            && $this->scopeReference === $scopeReference
            && $this->approvedRpoSeconds >= 0
            && $this->approvedRtoSeconds >= 0
            && self::isSafeRequiredText($this->approvalEvidenceReference)
            && $this->serviceCriticalityReviewed === true
            && $this->objectivesApproved === true;
    }

    private static function isSafeRequiredText(string $value): bool
    {
        return trim($value) !== '' && preg_match('/\p{Cc}/u', $value) === 0;
    }
}
