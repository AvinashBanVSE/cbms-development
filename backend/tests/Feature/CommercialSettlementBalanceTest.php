<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialSettlementBalance;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialSettlementBalanceTest extends TestCase
{
    public function test_balance_requires_consistent_nonnegative_inr_totals(): void
    {
        $balance = new CommercialSettlementBalance('main-portal', 'obligation:one', 1000, 250, 300, 700, 'INR');

        self::assertSame('partially_settled', $balance->status());
        self::assertSame(700, $balance->outstandingMinor);
    }

    public function test_balance_rejects_negative_overallocated_or_inconsistent_values(): void
    {
        foreach ([
            ['amountMinor' => 0],
            ['reservedMinor' => -1],
            ['settledMinor' => -1],
            ['outstandingMinor' => -1],
            ['currency' => 'USD'],
            ['reservedMinor' => 701],
            ['settledMinor' => 1001],
            ['outstandingMinor' => 699],
            ['contextReference' => 'bad context'],
        ] as $overrides) {
            try {
                $this->balance(...$overrides);
                self::fail('An inconsistent settlement balance was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    /** @param array<string,int|string> $overrides */
    private function balance(
        string $contextReference = 'main-portal',
        string $obligationReference = 'obligation:one',
        int $amountMinor = 1000,
        int $reservedMinor = 250,
        int $settledMinor = 300,
        int $outstandingMinor = 700,
        string $currency = 'INR',
    ): CommercialSettlementBalance {
        return new CommercialSettlementBalance(
            $overrides['contextReference'] ?? $contextReference,
            $overrides['obligationReference'] ?? $obligationReference,
            $overrides['amountMinor'] ?? $amountMinor,
            $overrides['reservedMinor'] ?? $reservedMinor,
            $overrides['settledMinor'] ?? $settledMinor,
            $overrides['outstandingMinor'] ?? $outstandingMinor,
            $overrides['currency'] ?? $currency,
        );
    }
}
