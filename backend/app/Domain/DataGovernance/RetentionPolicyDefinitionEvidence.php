<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Current validation evidence for one definition transition. */
final readonly class RetentionPolicyDefinitionEvidence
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
        public RetentionPolicyDefinitionState $from,
        public RetentionPolicyDefinitionState $to,
        public ?bool $existingProtectionMaintained,
        public ?bool $effectivePublishedVersionEligible = null,
        public ?bool $activationValidated = null,
        public ?bool $impactReviewed = null,
        public ?bool $dependentTypesGoverned = null,
        public ?bool $retirementAuthorized = null,
    ) {
        foreach ([$contextReference, $actorReference, $reasonReference,
            $authorizationEvidenceReference, $mandatoryAuditEvidenceReference] as $reference) {
            if (preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Retention policy definition transition evidence is unavailable.');
            }
        }
    }

    public function appliesTo(
        CanonicalIdentifier $definitionId,
        int $expectedVersion,
        RetentionPolicyDefinitionState $from,
        RetentionPolicyDefinitionState $to,
    ): bool {
        return $this->definitionId->value === $definitionId->value
            && $this->expectedVersion === $expectedVersion
            && $this->from === $from
            && $this->to === $to;
    }
}
