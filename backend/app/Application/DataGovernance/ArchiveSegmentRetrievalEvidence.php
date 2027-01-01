<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Authorization and mandatory audit facts supplied by their owning boundary. */
final readonly class ArchiveSegmentRetrievalEvidence
{
    public function __construct(
        public CanonicalIdentifier $retrievalOperationId,
        public CanonicalIdentifier $archiveId,
        public string $manifestFingerprint,
        public string $segmentId,
        public CanonicalIdentifier $actorId,
        public CanonicalIdentifier $contextId,
        public DateTimeImmutable $retrievedAt,
        public ?bool $authorizedReadSucceeded,
        public ?string $mandatoryAuditEvidenceReference,
    ) {}

    public function appliesTo(
        CanonicalIdentifier $retrievalOperationId,
        ArchiveManifest $manifest,
        ArchiveManifestSegment $segment,
        ObjectStorageAccessRequest $access,
    ): bool {
        $verification = $manifest->verification;

        return $verification !== null
            && $this->retrievalOperationId->value === $retrievalOperationId->value
            && $this->archiveId->value === $manifest->archiveId->value
            && hash_equals($manifest->fingerprint(), $this->manifestFingerprint)
            && $this->segmentId === $segment->segmentId
            && $this->actorId->value === $access->actor->value
            && $this->contextId->value === $access->context->value
            && $access->purpose === 'archive_read'
            && $this->authorizedReadSucceeded === true
            && $this->retrievedAt >= $verification->verifiedAt
            && $this->mandatoryAuditEvidenceReference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->mandatoryAuditEvidenceReference) === 1;
    }
}
