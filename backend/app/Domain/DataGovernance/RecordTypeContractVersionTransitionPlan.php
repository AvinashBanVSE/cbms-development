<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Immutable version transition intent; publication does not activate a record type. */
final readonly class RecordTypeContractVersionTransitionPlan
{
    public function __construct(
        public CanonicalIdentifier $versionId,
        public RecordTypeContractVersionState $from,
        public RecordTypeContractVersionState $to,
        public string $contextReference,
        public string $actorReference,
        public DateTimeImmutable $transitionedAt,
        public string $reasonReference,
        public CanonicalIdentifier $correlationId,
        public string $authorizationEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}
}
