<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

final readonly class CommercialSettlementBalance
{
    public function __construct(
        public string $contextReference,
        public string $obligationReference,
        public int $amountMinor,
        public int $reservedMinor,
        public int $settledMinor,
        public int $outstandingMinor,
        public string $currency,
    ) {
        foreach ([$contextReference, $obligationReference] as $reference) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Commercial settlement balance identity is unavailable.');
            }
        }
        if ($amountMinor < 1 || $reservedMinor < 0 || $settledMinor < 0 || $outstandingMinor < 0
            || $currency !== 'INR' || $settledMinor > $amountMinor
            || $reservedMinor > $amountMinor - $settledMinor
            || $outstandingMinor !== $amountMinor - $settledMinor) {
            throw new InvalidArgumentException('Commercial settlement balance is unavailable.');
        }
    }

    public function status(): string
    {
        if ($this->settledMinor === 0) {
            return 'unsettled';
        }
        if ($this->outstandingMinor === 0) {
            return 'fully_settled';
        }

        return 'partially_settled';
    }
}
