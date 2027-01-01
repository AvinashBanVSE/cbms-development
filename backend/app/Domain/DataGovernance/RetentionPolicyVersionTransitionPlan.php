<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Version transition intent; publication does not select an effective policy. */
final readonly class RetentionPolicyVersionTransitionPlan
{
    public function __construct(
        public CanonicalIdentifier $versionId,
        public RetentionPolicyVersionState $from,
        public RetentionPolicyVersionState $to,
        public string $contextReference,
        public string $actorReference,
        public DateTimeImmutable $transitionedAt,
        public string $reasonReference,
        public CanonicalIdentifier $correlationId,
        public string $authorizationEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}
}
