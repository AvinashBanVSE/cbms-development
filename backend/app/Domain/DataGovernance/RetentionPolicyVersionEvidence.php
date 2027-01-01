<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Verified publication/discard prerequisites; no field activates a version. */
final readonly class RetentionPolicyVersionEvidence
{
    public function __construct(
        public CanonicalIdentifier $versionId,
        public string $contextReference,
        public string $actorReference,
        public DateTimeImmutable $transitionedAt,
        public string $reasonReference,
        public CanonicalIdentifier $correlationId,
        public string $authorizationEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public RetentionPolicyVersionState $from,
        public RetentionPolicyVersionState $to,
        public ?bool $authorized,
        public ?bool $semanticValidationComplete = null,
        public ?bool $impactReviewed = null,
        public ?bool $parentEligible = null,
    ) {
        foreach ([$contextReference, $actorReference, $reasonReference,
            $authorizationEvidenceReference, $mandatoryAuditEvidenceReference] as $reference) {
            if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Retention policy version transition evidence is unavailable.');
            }
        }
    }

    public function appliesTo(
        CanonicalIdentifier $versionId,
        RetentionPolicyVersionState $from,
        RetentionPolicyVersionState $to,
    ): bool {
        return $this->versionId->value === $versionId->value
            && $this->from === $from
            && $this->to === $to;
    }
}
