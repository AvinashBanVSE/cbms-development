<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Exact archive export preparation; download requires its own live authorization check. */
final readonly class ArchiveExportPlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public int $expectedArchiveVersion,
        public string $manifestFingerprint,
        public string $purpose,
        public bool $temporaryPackageProtected,
        public bool $downloadAuthorityMustBeRevalidated,
        public bool $humanFacingStorageLinkProhibited,
    ) {}
}
