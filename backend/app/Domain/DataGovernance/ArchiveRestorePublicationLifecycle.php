<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/** Group 13 13.08.R19-R21: revalidate exact restore scope before publication. */
final class ArchiveRestorePublicationLifecycle
{
    public static function plan(
        ArchiveRestorePlan $request,
        ArchiveRestorePublicationEvidence $evidence,
    ): ArchiveRestorePublicationPlan {
        if ($request->mode === ArchiveRestoreMode::IsolatedInspection
            || ! $request->stageAccessRestricted
            || ! $request->suppressExternalEffects
            || ! $request->requiresSeparatePublicationAuthority
            || ! self::hasExactTargetBinding($request)
            || ! $evidence->passesFor($request)) {
            throw new InvalidArgumentException('Archive restore publication preflight is incomplete.');
        }

        return new ArchiveRestorePublicationPlan(
            $request->operationId,
            $request->archiveId,
            $request->sourceArchiveVersion,
            $request->sourceManifestFingerprint,
            $request->sourceScope,
            $request->sourceContext,
            $request->sourceCutoff,
            $request->destinationContext,
            $request->purpose,
            $request->targetIdentity,
            $request->expectedTargetState,
            $request->expectedTargetVersion,
            $evidence->evidenceReference,
            $evidence->mandatoryAuditEvidenceReference,
            true,
            true,
        );
    }

    private static function hasExactTargetBinding(ArchiveRestorePlan $request): bool
    {
        if ($request->targetIdentity === null
            || trim($request->targetIdentity) === ''
            || preg_match('/\p{Cc}/u', $request->targetIdentity) !== 0
            || $request->expectedTargetVersion === null
            || $request->expectedTargetVersion < 0) {
            return false;
        }

        return $request->expectedTargetVersion === 0
            || ($request->expectedTargetState !== null
                && trim($request->expectedTargetState) !== ''
                && preg_match('/\p{Cc}/u', $request->expectedTargetState) === 0);
    }
}
