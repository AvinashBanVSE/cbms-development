<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Read-only preparation for removing one operational copy; no delete is performed. */
final readonly class OperationalCopyRemovalPlan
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
        public DateTimeImmutable $sourceCutoff,
        public bool $closureRelated,
        public ?string $offboardingWindowFingerprint,
    ) {}
}
