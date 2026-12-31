<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialPriceSelection;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialPriceSelectionTest extends TestCase
{
    public function test_price_selection_accepts_a_valid_zero_price_and_exact_term(): void
    {
        $selection = $this->selection(amountMinor: 0);

        self::assertSame(0, $selection->amountMinor);
        self::assertSame('INR', $selection->currency);
        self::assertSame(1, $selection->productVersion);
    }

    public function test_price_selection_rejects_invalid_financial_and_version_facts(): void
    {
        foreach ([
            ['amountMinor' => -1],
            ['currency' => 'USD'],
            ['productVersion' => 0],
            ['priceBookVersion' => 0],
            ['validUntil' => new DateTimeImmutable('2030-01-01T00:00:00Z')],
            ['priceReference' => 'Price with spaces'],
        ] as $overrides) {
            try {
                $this->selection(...$overrides);
                self::fail('An invalid commercial price selection was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function selection(
        string $productReference = 'product.customer',
        int $productVersion = 1,
        string $commercialContextReference = 'main-portal.direct',
        string $priceReference = 'price.monthly',
        string $currency = 'INR',
        int $amountMinor = 12500,
        string $billingIntervalReference = 'interval.monthly',
        string $eligibilityReference = 'eligibility.standard',
        ?DateTimeImmutable $validFrom = null,
        ?DateTimeImmutable $validUntil = null,
        string $priceBookReference = 'pricebook.customer',
        int $priceBookVersion = 1,
    ): CommercialPriceSelection {
        return new CommercialPriceSelection(
            $productReference,
            $productVersion,
            $commercialContextReference,
            $priceReference,
            $currency,
            $amountMinor,
            $billingIntervalReference,
            $eligibilityReference,
            $validFrom ?? new DateTimeImmutable('2030-01-01T00:00:00Z'),
            $validUntil ?? new DateTimeImmutable('2031-01-01T00:00:00Z'),
            $priceBookReference,
            $priceBookVersion,
        );
    }
}
