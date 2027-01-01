<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/** Registered logical scope, not arbitrary SQL, a physical path, or authority. */
final readonly class PreservationHoldScope
{
    public function __construct(
        public PreservationHoldScopeKind $kind,
        public string $context,
        public string $stableReference,
        public PreservationHoldCoverageMode $coverageMode,
        public ?string $dynamicCoverageContractReference = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $context) !== 1
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $stableReference) !== 1
            || ($coverageMode === PreservationHoldCoverageMode::RegisteredDynamic
                && ($dynamicCoverageContractReference === null
                    || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $dynamicCoverageContractReference) !== 1))
            || ($coverageMode === PreservationHoldCoverageMode::FixedMembership
                && $dynamicCoverageContractReference !== null)) {
            throw new InvalidArgumentException('Preservation hold scope unavailable.');
        }
    }
}
