<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Actual outcome identity recorded for one exact archive restore selection. */
final readonly class ArchiveRestoreWorkOutcomeEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public int $sourceArchiveVersion,
        public string $sourceManifestFingerprint,
        public string $destinationContext,
        public string $purpose,
        public ?string $targetIdentity,
        public ?string $targetState,
        public ?int $targetVersion,
        public string $outcomeEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
        public DateTimeImmutable $occurredAt,
    ) {
        if ($sourceArchiveVersion < 1 || ($targetVersion !== null && $targetVersion < 0)
            || preg_match('/^[a-f0-9]{64}$/D', $sourceManifestFingerprint) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $destinationContext) !== 1
            || trim($purpose) === '' || preg_match('/\p{Cc}/u', $purpose) !== 0
            || ($targetIdentity !== null && trim($targetIdentity) === '')
            || ($targetState !== null && trim($targetState) === '')
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $outcomeEvidenceReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $mandatoryAuditEvidenceReference) !== 1) {
            throw new InvalidArgumentException('Archive restore outcome evidence is unavailable.');
        }
    }
}
