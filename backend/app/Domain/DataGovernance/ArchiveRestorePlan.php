<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Restore request fenced for restricted staging; it grants no live publication authority. */
final readonly class ArchiveRestorePlan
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
        public ArchiveRestoreMode $mode,
        public string $purpose,
        public ?string $targetIdentity,
        public ?string $expectedTargetState,
        public ?int $expectedTargetVersion,
        public bool $stageAccessRestricted,
        public bool $suppressExternalEffects,
        public bool $requiresSeparatePublicationAuthority,
    ) {}
}
