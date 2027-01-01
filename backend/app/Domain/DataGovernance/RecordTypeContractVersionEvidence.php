<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Context-bound evidence for publishing or discarding one immutable record-type contract version. */
final readonly class RecordTypeContractVersionEvidence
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
        public RecordTypeContractVersionState $from,
        public RecordTypeContractVersionState $to,
        public ?bool $authorized,
        public ?bool $semanticValidationComplete = null,
        public ?bool $impactCompatibilityReviewed = null,
        public ?bool $parentEligible = null,
    ) {
        foreach ([$contextReference, $actorReference, $reasonReference,
            $authorizationEvidenceReference, $mandatoryAuditEvidenceReference] as $reference) {
            if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Record type contract version evidence is unavailable.');
            }
        }
    }

    public function appliesTo(
        CanonicalIdentifier $versionId,
        RecordTypeContractVersionState $from,
        RecordTypeContractVersionState $to,
    ): bool {
        return $this->versionId->value === $versionId->value
            && $this->from === $from
            && $this->to === $to;
    }
}
