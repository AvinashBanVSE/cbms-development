<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Revalidated publication preflight; it does not publish or grant publication authority. */
final readonly class ArchiveRestorePublicationPlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public string $sourceManifestFingerprint,
        public string $destinationContext,
        public ?string $targetIdentity,
        public ?string $targetState,
        public ?int $targetVersion,
        public string $evidenceReference,
        public bool $requiresSeparatePublicationAuthority,
        public bool $requiresAtomicPublication,
    ) {}
}
