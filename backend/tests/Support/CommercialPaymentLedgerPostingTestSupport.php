<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialLedgerPostingTemplateDefinition;
use App\Application\Commercial\CommercialLedgerPostingTemplateStore;
use App\Application\Commercial\CommercialLedgerStore;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

final class CommercialPaymentLedgerPostingTestSupport
{
    public static function configure(AuthorityChangeGuard $authority, CanonicalIdentifier $actor, string $context): void
    {
        $suffix = substr(hash('sha256', $context), 0, 16);
        $cash = 'ledger:payment-cash:'.$suffix;
        $receivable = 'ledger:payment-receivable:'.$suffix;
        $ledger = new CommercialLedgerStore($authority);
        $ledger->registerAccount($context, $cash, 'INR', $actor, 'register payment allocation debit account');
        $ledger->registerAccount($context, $receivable, 'INR', $actor,
            'register payment allocation credit account');
        $ledger->openPeriod($context, 'period:payment-allocation:'.$suffix,
            new DateTimeImmutable('2000-01-01T00:00:00Z'), new DateTimeImmutable('2100-01-01T00:00:00Z'),
            $actor, 'open payment allocation ledger period');
        (new CommercialLedgerPostingTemplateStore($authority))->register(
            new CommercialLedgerPostingTemplateDefinition(
                $context, 'template:payment-allocation:'.$suffix, 1,
                'payment-allocation.debit', $cash, 'payment-allocation.credit', $receivable,
                new DateTimeImmutable('2000-01-01T00:00:00Z'),
            ), $actor, 'register payment allocation posting template',
        );
    }
}
