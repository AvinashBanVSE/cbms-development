<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Observed completion evidence for one exact operational-copy removal selection. */
final readonly class OperationalCopyRemovalOutcomeEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public ObjectStorageReference $targetReference,
        public ObjectStorageLogicalReference $targetLogicalReference,
        public ObjectStorageObjectKind $targetKind,
        public int $expectedTargetVersion,
        public CanonicalIdentifier $verifiedArchiveId,
        public string $verifiedArchiveFingerprint,
        public string $recordPurposeCode,
        public ?string $retentionPolicyCode,
        public string $disposalEvidenceFingerprint,
        public string $mandatoryAuditEvidenceReference,
        public int $revalidatedTargetVersion,
        public ?bool $currentAuthorityVerified,
        public ?bool $targetVersionCurrent,
        public ?bool $retentionAndLawfulPurposeVerified,
        public ?bool $preservationCoverageClear,
        public ?bool $dependenciesClear,
        public ?bool $archiveStillVerified,
        public ?bool $offboardingWindowStillCompleted,
        public ?bool $removalConfirmed,
        public string $outcomeEvidenceReference,
        public DateTimeImmutable $occurredAt,
    ) {
        if ($expectedTargetVersion < 1 || $revalidatedTargetVersion < 1
            || preg_match('/^[a-f0-9]{64}$/D', $verifiedArchiveFingerprint) !== 1
            || preg_match('/^[a-z][a-z0-9_]*(?:\\.[a-z][a-z0-9_]*)+$/D', $recordPurposeCode) !== 1
            || ($retentionPolicyCode !== null
                && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $retentionPolicyCode) !== 1)
            || preg_match('/^[a-f0-9]{64}$/D', $disposalEvidenceFingerprint) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $mandatoryAuditEvidenceReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $outcomeEvidenceReference) !== 1) {
            throw new InvalidArgumentException('Operational copy removal outcome evidence is unavailable.');
        }
    }
}
