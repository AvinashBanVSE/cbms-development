<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\OffboardingDownloadWindow;
use App\Domain\DataGovernance\OffboardingWindowCompletionEvidence;
use App\Domain\DataGovernance\OffboardingWindowOutcome;
use App\Shared\DataGovernance\DisposalEligibility;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Composes the existing record-purpose disposal gate with verified archival and
 * closure offboarding prerequisites. Group 13 13.07.R18-R19 and 13.10.
 */
final class OperationalCopyRemovalEligibility
{
    public static function plan(
        CanonicalIdentifier $operationId,
        ObjectStorageReference $targetReference,
        ObjectStorageLogicalReference $targetLogicalReference,
        ObjectStorageObjectKind $targetKind,
        int $expectedTargetVersion,
        RecordPurpose $purpose,
        ArchiveManifest $archive,
        bool $closureRelated,
        ?OffboardingDownloadWindow $offboardingDownloadWindow,
        ?DateTimeImmutable $offboardingEvaluatedAt,
        ?OffboardingWindowCompletionEvidence $offboardingCompletionEvidence,
        OperationalCopyRemovalEvidence $evidence,
    ): OperationalCopyRemovalPlan {
        $offboardingWindowOutcome = null;
        if ($offboardingDownloadWindow !== null && $offboardingEvaluatedAt !== null
            && $offboardingCompletionEvidence !== null) {
            $offboardingWindowOutcome = $offboardingDownloadWindow->evaluate(
                $offboardingEvaluatedAt,
                $offboardingCompletionEvidence,
            );
        }

        if ($targetKind === ObjectStorageObjectKind::Archive
            || $expectedTargetVersion < 1
            || ! $purpose->archiveEligible
            || ! in_array($archive->sourceContext, $purpose->contexts, true)
            || $archive->scope !== $targetLogicalReference->scope
            || ! $archive->isVerified()
            || ! $archive->containsLogicalReference($targetLogicalReference)
            || ($closureRelated && ($offboardingDownloadWindow === null
                || $offboardingEvaluatedAt === null
                || $offboardingCompletionEvidence === null
                || $offboardingWindowOutcome !== OffboardingWindowOutcome::CompletedForFurtherEvaluation))
            || (! $closureRelated && ($offboardingDownloadWindow !== null
                || $offboardingEvaluatedAt !== null
                || $offboardingCompletionEvidence !== null))
            || ! $evidence->matches(
                $operationId,
                $targetReference,
                $targetLogicalReference,
                $targetKind,
                $expectedTargetVersion,
                $archive,
                $closureRelated,
                $offboardingWindowOutcome,
                $offboardingDownloadWindow,
                $purpose,
            )
            || ! DisposalEligibility::eligible($purpose, $evidence->disposalEvidence)) {
            throw new InvalidArgumentException('Operational copy removal is not eligible.');
        }

        $disposalFacts = $evidence->disposalEvidence;
        ksort($disposalFacts, SORT_STRING);
        $disposalEvidenceFingerprint = hash('sha256', json_encode(
            $disposalFacts,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        ));

        return new OperationalCopyRemovalPlan(
            $operationId,
            $targetReference,
            $targetLogicalReference,
            $targetKind,
            $expectedTargetVersion,
            $archive->archiveId,
            $archive->fingerprint(),
            $purpose->code,
            $purpose->policyCode,
            $disposalEvidenceFingerprint,
            $evidence->mandatoryAuditEvidenceReference,
            $evidence->revalidationEvidenceReferences,
            $archive->sourceCutoff,
            $closureRelated,
            $offboardingDownloadWindow?->fingerprint(),
        );
    }
}
