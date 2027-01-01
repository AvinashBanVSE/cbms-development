<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialLedgerPostingTemplateDefinition;
use App\Application\Commercial\CommercialLedgerPostingTemplateStore;
use App\Application\Commercial\CommercialLedgerStore;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class CommercialLedgerPostingTemplateStoreTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private ?string $deniedOperation = null;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial ledger posting template registration denied.');
        }
    }

    public function test_registers_immutable_versioned_mapping_replays_exactly_and_rejects_overlapping_mapping(): void
    {
        $actor = CanonicalIdentifier::generate();
        $ledger = new CommercialLedgerStore($this);
        $ledger->registerAccount('commercial-account:template-test', 'ledger:cash:template-test', 'INR',
            $actor, 'register template debit account');
        $ledger->registerAccount('commercial-account:template-test', 'ledger:receivable:template-test', 'INR',
            $actor, 'register template credit account');
        $store = new CommercialLedgerPostingTemplateStore($this);
        $definition = $this->template('template:payments:test', 1,
            new DateTimeImmutable('2028-01-01T00:00:00Z'), null);

        $registered = $store->register($definition, $actor, 'register Payment Allocation mapping');
        self::assertSame($registered->value, $store->register(
            $definition, $actor, 'replay Payment Allocation mapping',
        )->value);
        self::assertDatabaseHas('commercial_ledger_posting_templates', [
            'id' => $registered->value,
            'context_reference' => 'commercial-account:template-test',
            'template_reference' => 'template:payments:test',
            'version' => 1,
            'source_event' => 'commercial.payment_allocated',
            'currency_code' => 'INR',
        ]);

        try {
            $store->register($this->template('template:payments:overlap', 1,
                new DateTimeImmutable('2029-01-01T00:00:00Z'), null), $actor, 'reject overlapping mapping');
            self::fail('An overlapping posting template mapping was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting template effective terms overlap.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('commercial_ledger_posting_templates')
            ->where('context_reference', 'commercial-account:template-test')->count());
    }

    public function test_denied_template_registration_persists_no_mapping(): void
    {
        $actor = CanonicalIdentifier::generate();
        $ledger = new CommercialLedgerStore($this);
        $ledger->registerAccount('commercial-account:template-denied', 'ledger:cash:template-denied', 'INR',
            $actor, 'register template debit account');
        $ledger->registerAccount('commercial-account:template-denied', 'ledger:receivable:template-denied', 'INR',
            $actor, 'register template credit account');
        $this->deniedOperation = 'commercial_ledger_posting_templates.register';

        try {
            (new CommercialLedgerPostingTemplateStore($this))->register($this->template('template:payments:denied', 1,
                new DateTimeImmutable('2028-01-01T00:00:00Z'), null), $actor, 'deny template registration');
            self::fail('An unauthorized posting template mapping was persisted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting template registration denied.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_ledger_posting_templates')
            ->where('template_reference', 'template:payments:denied')->count());
    }

    public function test_template_rejects_an_account_outside_its_context(): void
    {
        $actor = CanonicalIdentifier::generate();
        (new CommercialLedgerStore($this))->registerAccount('commercial-account:other-context',
            'ledger:cash:other-context', 'INR', $actor, 'register separate-context account');
        (new CommercialLedgerStore($this))->registerAccount('commercial-account:template-test',
            'ledger:receivable:template-test', 'INR', $actor, 'register template credit account');

        try {
            (new CommercialLedgerPostingTemplateStore($this))->register(
                new CommercialLedgerPostingTemplateDefinition(
                    'commercial-account:template-test', 'template:payments:wrong-context', 1,
                    'payment-allocation.debit', 'ledger:cash:other-context',
                    'payment-allocation.credit', 'ledger:receivable:template-test',
                    new DateTimeImmutable('2028-01-01T00:00:00Z'),
                ), $actor, 'reject cross-context account',
            );
            self::fail('A cross-context ledger account was accepted by a posting template.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting template account is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_ledger_posting_templates')
            ->where('template_reference', 'template:payments:wrong-context')->count());
    }

    private function template(
        string $reference,
        int $version,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until,
    ): CommercialLedgerPostingTemplateDefinition {
        return new CommercialLedgerPostingTemplateDefinition(
            'commercial-account:template-test', $reference, $version,
            'payment-allocation.debit', 'ledger:cash:template-test',
            'payment-allocation.credit', 'ledger:receivable:template-test', $from, $until,
        );
    }
}
