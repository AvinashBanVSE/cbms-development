<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Exact authoritative applicability decision for one effective policy and occurrence. */
final readonly class NotificationPolicyApplicabilityEvidence
{
    /** @param array<string,mixed> $applicability */
    public function __construct(
        public CanonicalIdentifier $policyId,
        public CanonicalIdentifier $policyVersionId,
        public int $effectiveGeneration,
        public CanonicalIdentifier $occurrenceId,
        public string $context,
        public string $contextReference,
        public array $applicability,
        public bool $applicable,
        public string $authorityEvidenceReference,
        public CarbonImmutable $evaluatedAt,
    ) {
        if ($effectiveGeneration < 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $context) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $contextReference) !== 1
            || trim($authorityEvidenceReference) !== $authorityEvidenceReference
            || $authorityEvidenceReference === ''
            || mb_strlen($authorityEvidenceReference) > 150
            || preg_match('/[\x00-\x1F\x7F]/', $authorityEvidenceReference) === 1) {
            throw new InvalidArgumentException('Notification policy applicability evidence is unavailable.');
        }
    }
}
