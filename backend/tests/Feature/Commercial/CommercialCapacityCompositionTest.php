<?php

declare(strict_types=1);

namespace Tests\Feature\Commercial;

use App\Application\Commercial\CommercialCapacityComposition;
use App\Application\Commercial\CommercialEntitlementComposition as Composition;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialCapacityCompositionTest extends TestCase
{
    public function test_additive_capacity_multiplies_each_accepted_contribution_by_quantity(): void
    {
        self::assertSame(19, CommercialCapacityComposition::effectiveLimit(7, [
            ['composition' => Composition::Additive, 'per_unit' => 3, 'quantity' => 2],
            ['composition' => Composition::Additive, 'per_unit' => 6, 'quantity' => 1],
        ]));
    }

    public function test_maximum_and_replacement_keep_their_typed_semantics(): void
    {
        self::assertSame(12, CommercialCapacityComposition::effectiveLimit(10, [
            ['composition' => Composition::Maximum, 'per_unit' => 6, 'quantity' => 2],
        ]));
        self::assertSame(8, CommercialCapacityComposition::effectiveLimit(10, [
            ['composition' => Composition::Replacement, 'per_unit' => 4, 'quantity' => 2],
        ]));
    }

    public function test_maximum_composes_quantity_adjusted_addons_without_summing_them(): void
    {
        self::assertSame(12, CommercialCapacityComposition::effectiveLimit(10, [
            ['composition' => Composition::Maximum, 'per_unit' => 6, 'quantity' => 2],
            ['composition' => Composition::Maximum, 'per_unit' => 8, 'quantity' => 1],
        ]));
    }

    public function test_one_exclusive_addon_composes_with_base_capacity(): void
    {
        self::assertSame(12, CommercialCapacityComposition::effectiveLimit(10, [
            ['composition' => Composition::Exclusive, 'per_unit' => 6, 'quantity' => 2],
        ]));
    }

    public function test_additive_maximum_and_exclusive_addons_preserve_an_unlimited_base(): void
    {
        foreach ([Composition::Additive, Composition::Maximum, Composition::Exclusive] as $composition) {
            self::assertNull(CommercialCapacityComposition::effectiveLimit(null, [
                ['composition' => $composition, 'per_unit' => 6, 'quantity' => 2],
            ]));
        }
    }

    public function test_one_explicit_replacement_addon_replaces_an_unlimited_base(): void
    {
        self::assertSame(8, CommercialCapacityComposition::effectiveLimit(null, [
            ['composition' => Composition::Replacement, 'per_unit' => 4, 'quantity' => 2],
        ]));
    }

    public function test_multiple_replacement_addons_fail_closed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CommercialCapacityComposition::effectiveLimit(10, [
            ['composition' => Composition::Replacement, 'per_unit' => 4, 'quantity' => 1],
            ['composition' => Composition::Replacement, 'per_unit' => 6, 'quantity' => 1],
        ]);
    }

    public function test_exclusive_conflict_mixed_rules_and_overflow_fail_closed(): void
    {
        foreach ([
            [Composition::Exclusive, Composition::Exclusive],
            [Composition::Additive, Composition::Maximum],
        ] as [$left, $right]) {
            try {
                CommercialCapacityComposition::effectiveLimit(3, [
                    ['composition' => $left, 'per_unit' => 1, 'quantity' => 1],
                    ['composition' => $right, 'per_unit' => 1, 'quantity' => 1],
                ]);
                self::fail('A conflicting capacity composition was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        CommercialCapacityComposition::effectiveLimit(1, [
            ['composition' => Composition::Additive, 'per_unit' => PHP_INT_MAX, 'quantity' => 2],
        ]);
    }

    public function test_additive_contributions_cannot_overflow_when_combined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CommercialCapacityComposition::effectiveLimit(0, [
            ['composition' => Composition::Additive, 'per_unit' => PHP_INT_MAX, 'quantity' => 1],
            ['composition' => Composition::Additive, 'per_unit' => 1, 'quantity' => 1],
        ]);
    }

    public function test_additive_base_and_addon_cannot_overflow_when_combined(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CommercialCapacityComposition::effectiveLimit(1, [
            ['composition' => Composition::Additive, 'per_unit' => PHP_INT_MAX, 'quantity' => 1],
        ]);
    }

    public function test_negative_contribution_and_nonpositive_quantity_fail_closed(): void
    {
        foreach ([
            ['composition' => Composition::Additive, 'per_unit' => -1, 'quantity' => 1],
            ['composition' => Composition::Additive, 'per_unit' => 1, 'quantity' => 0],
        ] as $contribution) {
            try {
                CommercialCapacityComposition::effectiveLimit(0, [$contribution]);
                self::fail('A negative contribution or nonpositive quantity was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial capacity composition is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_malformed_contribution_shapes_fail_with_the_domain_error(): void
    {
        foreach ([
            ['composition' => 'additive', 'per_unit' => 1, 'quantity' => 1],
            ['composition' => Composition::Additive, 'per_unit' => '1', 'quantity' => 1],
            ['composition' => Composition::Additive, 'per_unit' => 1],
            ['composition' => Composition::Additive, 'per_unit' => 1, 'quantity' => 1, 'formula' => '1 + 1'],
        ] as $contribution) {
            try {
                CommercialCapacityComposition::effectiveLimit(1, [$contribution]);
                self::fail('A malformed capacity contribution was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial capacity composition is unavailable.', $exception->getMessage());
            }
        }
        try {
            CommercialCapacityComposition::effectiveLimit(1, [
                'capacity.users' => ['composition' => Composition::Additive, 'per_unit' => 1, 'quantity' => 1],
            ]);
            self::fail('A sparse or associative contribution collection was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial capacity composition is unavailable.', $exception->getMessage());
        }
    }
}
