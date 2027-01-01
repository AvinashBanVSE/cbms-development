<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Recorded destination verification and authority cutover for one exact archive move. */
final readonly class ArchiveProviderMigrationOutcomeEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public string $sourceManifestFingerprint,
        public int $archiveVersion,
        public int $sourceObjectVersion,
        public ObjectStorageReference $sourceObjectReference,
        public ObjectStorageReference $destinationObjectReference,
        public string $destinationVerificationEvidenceReference,
        public string $authorityCutoverEvidenceReference,
        public bool $sourceCopyRetainedThroughCutover,
        public DateTimeImmutable $occurredAt,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $sourceManifestFingerprint) !== 1
            || $archiveVersion < 1
            || $sourceObjectVersion < 1
            || $sourceObjectReference->key() === $destinationObjectReference->key()
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $destinationVerificationEvidenceReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $authorityCutoverEvidenceReference) !== 1) {
            throw new InvalidArgumentException('Archive provider migration outcome evidence is unavailable.');
        }
    }
}
