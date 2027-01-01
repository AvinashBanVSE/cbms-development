<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/**
 * Plans the sole effective-hold transition, Active to terminal Released.
 * A release never resets retention or authorizes a blocked disposal.
 *
 * Group 13: 13.05.R02, R09, R13, R20; 13.11.R10.
 */
final class PreservationHoldLifecycle
{
    public static function planRelease(
        CanonicalIdentifier $holdId,
        int $expectedVersion,
        PreservationHoldState $current,
        PreservationHoldReleaseEvidence $evidence,
    ): PreservationHoldReleasePlan {
        if ($expectedVersion < 1 || $current !== PreservationHoldState::Active
            || $evidence->releaseAuthorityVerified !== true
            || ($evidence->approvalRequired && $evidence->approvalSatisfied !== true)
            || $evidence->impactedRecordsReviewed !== true
            || $evidence->overlappingHoldsReviewed !== true
            || ! is_string($evidence->reason)
            || trim($evidence->reason) === '') {
            throw new InvalidArgumentException('Preservation hold release is not eligible.');
        }

        return new PreservationHoldReleasePlan(
            $holdId,
            $expectedVersion,
            PreservationHoldState::Active,
            PreservationHoldState::Released,
            trim($evidence->reason),
        );
    }
}
