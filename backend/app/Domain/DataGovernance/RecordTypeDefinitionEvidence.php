<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Current, context-bound evidence for one record-type definition transition. */
final readonly class RecordTypeDefinitionEvidence
{
    public function __construct(
        public CanonicalIdentifier $definitionId,
        public int $expectedVersion,
        public string $contextReference,
        public string $actorReference,
        public DateTimeImmutable $transitionedAt,
        public string $reasonReference,
        public CanonicalIdentifier $correlationId,
        public string $authorizationEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public RecordTypeDefinitionState $from,
        public RecordTypeDefinitionState $to,
        public ?bool $authorized,
        public ?bool $effectivePublishedVersionEligible = null,
        public ?bool $applicabilityValidated = null,
        public ?bool $policySecurityDependenciesSatisfied = null,
        public ?bool $impactReviewed = null,
        public ?bool $dependentTypesGoverned = null,
        public ?bool $retirementAuthorized = null,
        public ?bool $existingProtectionMaintained = null,
    ) {
        if ($expectedVersion < 1) {
            throw new InvalidArgumentException('Record type definition transition evidence is unavailable.');
        }

        foreach ([$contextReference, $actorReference, $reasonReference,
            $authorizationEvidenceReference, $mandatoryAuditEvidenceReference] as $reference) {
            if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Record type definition transition evidence is unavailable.');
            }
        }
    }

    public function appliesTo(
        CanonicalIdentifier $definitionId,
        int $expectedVersion,
        RecordTypeDefinitionState $from,
        RecordTypeDefinitionState $to,
    ): bool {
        return $this->definitionId->value === $definitionId->value
            && $this->expectedVersion === $expectedVersion
            && $this->from === $from
            && $this->to === $to;
    }
}
