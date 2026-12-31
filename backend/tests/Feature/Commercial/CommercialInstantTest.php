<?php

declare(strict_types=1);

namespace Tests\Feature\Commercial;

use App\Application\Commercial\CommercialPriceBookDefinition;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommercialInstantTest extends TestCase
{
    private function book(string $start): CommercialPriceBookDefinition
    {
        return new CommercialPriceBookDefinition('product', 1, 'context', [[
            'price_reference' => 'price', 'currency' => 'INR', 'amount_minor' => 1,
            'billing_interval_reference' => 'interval', 'eligibility_reference' => 'eligible',
            'valid_from' => $start, 'valid_until' => '2028-02-29T00:00:00.000002Z',
        ]]);
    }

    public function test_one_microsecond_term_survives_catalogue_round_trip(): void
    {
        $start = '2028-02-29T05:30:00.000001+05:30';
        $book = CommercialPriceBookDefinition::fromArray($this->book($start)->toArray());
        self::assertSame($start, $book->prices[0]['valid_from']);
        self::assertSame('2028-02-29T00:00:00.000002+00:00', $book->prices[0]['valid_until']);
    }

    /** @return iterable<array{string}> */
    public static function invalidStarts(): iterable
    {
        foreach (['yesterday', '', '2027-02-29T00:00:00Z', '2027-01-01T00:00:00',
            '2027-01-01T00:00:00+05:60', '2027-01-01T00:00:00.0000001Z',
            '2028-02-29T05:30:00.000002+05:30'] as $start) {
            yield [$start];
        }
    }

    #[DataProvider('invalidStarts')]
    public function test_invalid_or_empty_term_is_rejected(string $start): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->book($start);
    }
}
