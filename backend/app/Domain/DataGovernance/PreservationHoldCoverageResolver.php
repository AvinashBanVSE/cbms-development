<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/**
 * Combines independently resolved hold matches for one target without letting release
 * of one hold erase another hold or treating incomplete scope coverage as clear.
 *
 * Group 13: 13.05.R05-R08, R15, R22; 13.11.R10, R22.
 */
final class PreservationHoldCoverageResolver
{
    /**
     * @param  list<PreservationHoldApplicability>  $matches
     */
    public static function resolve(?bool $coverageComplete, array $matches): PreservationHoldCoverage
    {
        if (in_array(PreservationHoldApplicability::Applicable, $matches, true)) {
            return PreservationHoldCoverage::Restricted;
        }

        if ($coverageComplete !== true
            || in_array(PreservationHoldApplicability::Unresolved, $matches, true)) {
            return PreservationHoldCoverage::Indeterminate;
        }

        return PreservationHoldCoverage::Clear;
    }
}
