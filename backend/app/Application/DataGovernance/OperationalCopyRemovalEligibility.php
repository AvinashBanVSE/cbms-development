<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\OffboardingWindowOutcome;
use App\Shared\DataGovernance\DisposalEligibility;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/**
 * Composes the existing record-purpose disposal gate with verified archival and
 * closure offboarding prerequisites. Group 13 13.07.R18-R19 and 13.10.
 */
final class OperationalCopyRemovalEligibility
{
    /**
     * @param  array<string, bool|null>  $disposalEvidence
     */
    public static function plan(
        CanonicalIdentifier $operationId,
        ObjectStorageReference $targetReference,
        ObjectStorageLogicalReference $targetLogicalReference,
        ObjectStorageObjectKind $targetKind,
        int $expectedTargetVersion,
        RecordPurpose $purpose,
        ArchiveManifest $archive,
        bool $closureRelated,
        ?OffboardingWindowOutcome $offboardingWindow,
        array $disposalEvidence,
    ): OperationalCopyRemovalPlan {
        if ($targetKind === ObjectStorageObjectKind::Archive
            || $expectedTargetVersion < 1
            || ! $purpose->archiveEligible
            || ! in_array($archive->sourceContext, $purpose->contexts, true)
            || $archive->scope !== $targetLogicalReference->scope
            || ! $archive->isVerified()
            || ! $archive->containsLogicalReference($targetLogicalReference)
            || ($closureRelated && $offboardingWindow !== OffboardingWindowOutcome::CompletedForFurtherEvaluation)
            || ! DisposalEligibility::eligible($purpose, $disposalEvidence)) {
            throw new InvalidArgumentException('Operational copy removal is not eligible.');
        }

        return new OperationalCopyRemovalPlan(
            $operationId,
            $targetReference,
            $targetLogicalReference,
            $targetKind,
            $expectedTargetVersion,
            $archive->archiveId,
            $closureRelated,
        );
    }
}
