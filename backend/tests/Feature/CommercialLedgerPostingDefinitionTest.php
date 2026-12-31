<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialLedgerPostingDefinition;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialLedgerPostingDefinitionTest extends TestCase
{
    public function test_posting_rejects_duplicate_line_identity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Commercial ledger line identity is duplicated.');

        $this->posting([
            ['line_reference' => 'line:same', 'account_reference' => 'account:receivable',
                'side' => 'debit', 'amount_minor' => 100],
            ['line_reference' => 'line:same', 'account_reference' => 'account:revenue',
                'side' => 'credit', 'amount_minor' => 100],
        ]);
    }

    public function test_posting_rejects_integer_overflow_in_balanced_totals(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Commercial ledger total is unavailable.');

        $this->posting([
            ['line_reference' => 'line:debit-large', 'account_reference' => 'account:receivable',
                'side' => 'debit', 'amount_minor' => PHP_INT_MAX],
            ['line_reference' => 'line:debit-overflow', 'account_reference' => 'account:receivable',
                'side' => 'debit', 'amount_minor' => 1],
            ['line_reference' => 'line:credit-large', 'account_reference' => 'account:revenue',
                'side' => 'credit', 'amount_minor' => PHP_INT_MAX],
            ['line_reference' => 'line:credit-overflow', 'account_reference' => 'account:revenue',
                'side' => 'credit', 'amount_minor' => 1],
        ]);
    }

    /** @param list<array{line_reference:string,account_reference:string,side:string,amount_minor:int}> $entries */
    private function posting(array $entries): CommercialLedgerPostingDefinition
    {
        return new CommercialLedgerPostingDefinition(
            'commercial-context:test',
            'period:2028',
            'INR',
            'event:test',
            'posting:test',
            new DateTimeImmutable('2028-01-01T00:00:00Z'),
            new DateTimeImmutable('2028-01-01T00:00:00Z'),
            $entries,
        );
    }
}
