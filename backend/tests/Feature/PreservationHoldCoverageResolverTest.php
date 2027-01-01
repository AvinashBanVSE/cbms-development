<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\DataGovernance\PreservationHoldApplicability;
use App\Domain\DataGovernance\PreservationHoldCoverage;
use App\Domain\DataGovernance\PreservationHoldCoverageResolver;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class PreservationHoldCoverageResolverTest extends TestCase
{
    #[Test]
    public function any_applicable_hold_restricts_the_target_even_with_other_unresolved_coverage(): void
    {
        $coverage = PreservationHoldCoverageResolver::resolve(false, [
            PreservationHoldApplicability::Unresolved,
            PreservationHoldApplicability::Applicable,
        ]);

        self::assertSame(PreservationHoldCoverage::Restricted, $coverage);
    }

    #[Test]
    public function complete_coverage_with_no_applicable_hold_is_clear(): void
    {
        $coverage = PreservationHoldCoverageResolver::resolve(true, [
            PreservationHoldApplicability::NotApplicable,
            PreservationHoldApplicability::NotApplicable,
        ]);

        self::assertSame(PreservationHoldCoverage::Clear, $coverage);
    }

    #[Test]
    public function empty_or_unresolved_incomplete_coverage_is_not_clear(): void
    {
        self::assertSame(
            PreservationHoldCoverage::Indeterminate,
            PreservationHoldCoverageResolver::resolve(null, []),
        );
        self::assertSame(
            PreservationHoldCoverage::Indeterminate,
            PreservationHoldCoverageResolver::resolve(true, [PreservationHoldApplicability::Unresolved]),
        );
    }

    #[Test]
    public function malformed_or_sparse_match_evidence_is_indeterminate(): void
    {
        self::assertSame(
            PreservationHoldCoverage::Indeterminate,
            PreservationHoldCoverageResolver::resolve(true, ['not-a-coverage-result']),
        );
        self::assertSame(
            PreservationHoldCoverage::Indeterminate,
            PreservationHoldCoverageResolver::resolve(true, [1 => PreservationHoldApplicability::NotApplicable]),
        );
    }
}
