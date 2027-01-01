<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Revalidated publication preflight; it does not publish or grant publication authority. */
final readonly class ArchiveRestorePublicationPlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public int $sourceArchiveVersion,
        public string $sourceManifestFingerprint,
        public string $sourceScope,
        public string $sourceContext,
        public DateTimeImmutable $sourceCutoff,
        public string $destinationContext,
        public string $purpose,
        public ?string $targetIdentity,
        public ?string $targetState,
        public ?int $targetVersion,
        public string $evidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public bool $requiresSeparatePublicationAuthority,
        public bool $requiresAtomicPublication,
    ) {}
}
