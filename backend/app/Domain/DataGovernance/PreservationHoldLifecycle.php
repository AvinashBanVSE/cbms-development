<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Plans the sole effective-hold transition, Active to terminal Released.
 * A release never resets retention or authorizes a blocked disposal.
 *
 * Group 13: 13.05.R02, R09, R13, R20; 13.11.R10.
 */
final class PreservationHoldLifecycle
{
    /** Group 13 13.05.R12, R23: an overdue or unresolved review escalates; it never releases a hold. */
    public static function planReview(
        CanonicalIdentifier $reviewId,
        CanonicalIdentifier $holdId,
        int $expectedHoldVersion,
        DateTimeImmutable $reviewedAt,
        PreservationHoldReviewEvidence $evidence,
    ): PreservationHoldReviewPlan {
        if ($reviewId->value === $holdId->value || $expectedHoldVersion < 1
            || ! $evidence->appliesTo($reviewId, $holdId, $expectedHoldVersion, $reviewedAt)
            || $evidence->reviewIsDue === false) {
            throw new InvalidArgumentException('Preservation hold review is not eligible.');
        }

        return new PreservationHoldReviewPlan(
            $reviewId,
            $holdId,
            $expectedHoldVersion,
            $reviewedAt,
            $evidence->isComplete()
                ? PreservationHoldReviewOutcome::ConfirmedActive
                : PreservationHoldReviewOutcome::EscalationRequired,
            $evidence->safeMandatoryAuditEvidenceReference(),
        );
    }

    /** Group 13 13.05.R13, R23: linked append-only scope amendment with current review. */
    public static function planScopeAmendment(
        CanonicalIdentifier $amendmentId,
        CanonicalIdentifier $holdId,
        int $expectedHoldVersion,
        PreservationHoldScope $previousScope,
        PreservationHoldScope $newScope,
        PreservationHoldScopeChange $change,
        string $reasonReference,
        DateTimeImmutable $effectiveAt,
        PreservationHoldAmendmentEvidence $evidence,
    ): PreservationHoldAmendmentPlan {
        if ($amendmentId->value === $holdId->value || $expectedHoldVersion < 1 || $expectedHoldVersion === PHP_INT_MAX
            || self::sameScope($previousScope, $newScope)
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reasonReference) !== 1
            || ! $evidence->appliesTo(
                $amendmentId, $holdId, $expectedHoldVersion, $previousScope, $newScope, $change, $reasonReference, $effectiveAt,
            )
            || $evidence->currentAuthorityVerified !== true || $evidence->activeHoldVerified !== true
            || $evidence->affectedRecordsReviewed !== true
            || ! $evidence->hasValidApprovalEvidence()
            || $evidence->scopeContextAuthorized !== true
            || $evidence->changeClassificationVerified !== true
            || ($change === PreservationHoldScopeChange::Broadening && $evidence->broadeningBoundedAndJustified !== true)
            || $evidence->mandatoryAuditAvailable !== true) {
            throw new InvalidArgumentException('Preservation hold scope amendment is not eligible.');
        }

        return new PreservationHoldAmendmentPlan(
            $amendmentId,
            $holdId,
            $expectedHoldVersion,
            $previousScope,
            $newScope,
            $change,
            $reasonReference,
            $effectiveAt,
            $evidence->applicableApprovalReference,
        );
    }

    private static function sameScope(PreservationHoldScope $left, PreservationHoldScope $right): bool
    {
        return $left->kind === $right->kind
            && $left->context === $right->context
            && $left->stableReference === $right->stableReference
            && $left->coverageMode === $right->coverageMode
            && $left->dynamicCoverageContractReference === $right->dynamicCoverageContractReference;
    }

    public static function planRelease(
        CanonicalIdentifier $holdId,
        int $expectedVersion,
        PreservationHoldState $current,
        PreservationHoldReleaseEvidence $evidence,
    ): PreservationHoldReleasePlan {
        if ($expectedVersion < 1 || $expectedVersion === PHP_INT_MAX || $current !== PreservationHoldState::Active
            || ! $evidence->appliesTo($holdId, $expectedVersion)
            || $evidence->releaseAuthorityVerified !== true
            || ($evidence->approvalRequired && ($evidence->approvalSatisfied !== true
                || ! is_string($evidence->approvalReference)
                || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $evidence->approvalReference) !== 1))
            || (! $evidence->approvalRequired && ($evidence->approvalSatisfied !== null
                || $evidence->approvalReference !== null))
            || $evidence->impactedRecordsReviewed !== true
            || $evidence->overlappingHoldsReviewed !== true
            || $evidence->safeMandatoryAuditEvidenceReference() === null
            || ! is_string($evidence->reason)
            || trim($evidence->reason) === ''
            || preg_match('/[\x00-\x1F\x7F]/', $evidence->reason) === 1) {
            throw new InvalidArgumentException('Preservation hold release is not eligible.');
        }

        return new PreservationHoldReleasePlan(
            $holdId,
            $expectedVersion,
            PreservationHoldState::Active,
            PreservationHoldState::Released,
            trim($evidence->reason),
            $evidence->approvalReference,
            $evidence->safeMandatoryAuditEvidenceReference(),
        );
    }
}
