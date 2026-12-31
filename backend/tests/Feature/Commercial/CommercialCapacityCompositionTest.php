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
        self::assertSame(11, CommercialCapacityComposition::effectiveLimit(10, [
            ['composition' => Composition::Maximum, 'per_unit' => 4, 'quantity' => 2],
        ]));
        self::assertSame(8, CommercialCapacityComposition::effectiveLimit(10, [
            ['composition' => Composition::Replacement, 'per_unit' => 4, 'quantity' => 2],
        ]));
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
}
