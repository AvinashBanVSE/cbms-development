<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Version-bound preparation; old authority stays in place until verified cutover. */
final readonly class ArchiveProviderMigrationPlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public string $sourceManifestFingerprint,
        public DateTimeImmutable $sourceCutoff,
        public int $expectedArchiveVersion,
        public int $expectedObjectVersion,
        public ObjectStorageReference $currentObjectReference,
        public ObjectStorageReference $destinationObjectReference,
        public bool $retainCurrentCopyUntilDestinationVerified,
        public bool $switchAuthoritativeReferenceOnlyAfterVerification,
    ) {}
}
