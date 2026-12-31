<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class CommercialPriceSelection
{
    public function __construct(
        public string $productReference,
        public int $productVersion,
        public string $commercialContextReference,
        public string $priceReference,
        public string $currency,
        public int $amountMinor,
        public string $billingIntervalReference,
        public string $eligibilityReference,
        public DateTimeImmutable $validFrom,
        public DateTimeImmutable $validUntil,
        public string $priceBookReference,
        public int $priceBookVersion,
    ) {
        foreach ([$productReference, $commercialContextReference, $priceReference,
            $billingIntervalReference, $eligibilityReference, $priceBookReference] as $reference) {
            if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Commercial price selection reference is unavailable.');
            }
        }
        if ($productVersion < 1 || $priceBookVersion < 1
            || $currency !== 'INR' || $amountMinor < 0 || $validUntil <= $validFrom) {
            throw new InvalidArgumentException('Commercial price selection is unavailable.');
        }
    }
}
