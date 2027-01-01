<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialEventContracts;
use App\Application\Commercial\CommercialInvoiceDefinition;
use App\Application\Commercial\CommercialInvoiceGovernanceEvidence;
use App\Application\Commercial\CommercialInvoiceResponsibilityContext;
use App\Application\Commercial\CommercialInvoiceStore;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class CommercialInvoiceLifecycleTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    /** @var list<string> */
    private array $operations = [];

    private ?string $deniedOperation = null;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial invoice creation denied.');
        }
        $this->operations[] = $operation;
    }

    public function test_zero_payable_issue_preserves_both_events_without_a_payment(): void
    {
        [$actor, $store] = $this->fixtures();
        $lines = $this->lines();
        $lines[0]['amount_minor'] = 0;
        $invoice = $store->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', 'commercial-account:invoice-1', 'INR', now()->toDateTimeImmutable(), $lines,
            new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture', 'billing:fixture', 'tax:fixture'),
        ), $actor, 'record accepted zero terms');
        self::assertSame(3, $store->issue($invoice, 1, $actor, 'issue zero payable'));
        $attempt = DB::table('execution_attempts')->where('owner', 'commercial')
            ->where('operation', 'commercial.invoice.issue')->where('context_key', 'invoice:'.$invoice->value)
            ->where('request_key', 'revision:1')->first();
        self::assertNotNull($attempt);
        self::assertSame('committed', $attempt->status);
        $outbox = DB::table('durable_outbox')->where('attempt_id', $attempt->id)
            ->where('event', CommercialEventContracts::INVOICE_ISSUED)->first();
        self::assertNotNull($outbox);
        self::assertSame([
            'invoice_id' => $invoice->value,
            'commercial_account_reference' => 'commercial-account:invoice-1',
        ], json_decode($outbox->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('paid', $store->snapshot($invoice)['state']);
        self::assertSame(['draft', 'open', 'paid'], DB::table('commercial_invoice_history')
            ->where('invoice_id', $invoice->value)->orderBy('revision')->pluck('state')->all());
        self::assertFalse(DB::table('commercial_payment_allocations')->where('invoice_id', $invoice->value)->exists());
        self::assertSame(3, $store->issue($invoice, 1, $actor, 'issue zero payable'));
        self::assertSame(1, DB::table('durable_outbox')->where('attempt_id', $attempt->id)
            ->where('event', CommercialEventContracts::INVOICE_ISSUED)->count());
        $this->expectException(InvalidArgumentException::class);
        $store->issue($invoice, 3, $actor, 'reject duplicate issue');
    }

    public function test_negative_invoice_line_remains_invalid(): void
    {
        $lines = $this->lines();
        $lines[0]['amount_minor'] = -1;
        $this->expectException(InvalidArgumentException::class);
        new CommercialInvoiceDefinition('main-portal:direct', 'commercial-account:invoice-1',
            'INR', now()->toDateTimeImmutable(), $lines,
            new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture', 'billing:fixture', 'tax:fixture'));
    }

    public function test_invoice_creation_rejects_malformed_utf8_and_control_bytes_in_audit_reasons(): void
    {
        [$actor, $store] = $this->fixtures();
        $before = DB::table('commercial_invoices')->count();

        foreach (["malformed\xC3\x28", "control\x1Fbyte", "delete\x7Fbyte"] as $reason) {
            try {
                $store->createDraft($this->definition(now()->addDay()->toDateTimeImmutable()), $actor, $reason);
                self::fail('A malformed audit reason was accepted for invoice creation.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial invoice reason is unavailable.', $exception->getMessage());
            }
        }

        self::assertSame($before, DB::table('commercial_invoices')->count());
    }

    public function test_invoice_canonical_snapshot_preserves_due_time_microseconds(): void
    {
        $snapshot = json_decode($this->definition(
            new DateTimeImmutable('2028-06-01T00:00:00.123456+00:00'),
        )->canonicalSnapshot(), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($snapshot);
        self::assertSame('2028-06-01T00:00:00.123456+00:00', $snapshot['due_at'] ?? null);
    }

    public function test_creates_an_immutable_draft_snapshot_and_marks_an_issued_invoice_past_due_by_server_time(): void
    {
        [$actor, $store] = $this->fixtures();
        $invoice = $store->createDraft($this->definition(now()->subDay()->toDateTimeImmutable()),
            $actor, 'create reviewed invoice draft');
        self::assertSame('draft', $store->snapshot($invoice)['state']);
        self::assertSame(1500, $store->snapshot($invoice)['total_minor']);
        self::assertSame([
            'seller_reference' => 'seller:fixture',
            'issuer_reference' => 'issuer:fixture',
            'billing_party_reference' => 'billing:fixture',
            'tax_context_reference' => 'tax:fixture',
        ], $store->snapshot($invoice)['responsibility']);
        self::assertSame(1, DB::table('commercial_invoice_lines')->where('invoice_id', $invoice->value)->count());
        self::assertSame(2, $store->issue($invoice, 1, $actor, 'issue accepted invoice'));
        self::assertSame('open', $store->snapshot($invoice)['state']);
        self::assertSame(3, $store->markPastDue($invoice, 2, $actor, 'mark invoice past due'));
        self::assertSame('past_due', $store->snapshot($invoice)['state']);
        self::assertSame(3, DB::table('commercial_invoice_history')->where('invoice_id', $invoice->value)->count());
        self::assertSame(2, $store->issue($invoice, 1, $actor, 'issue accepted invoice'));
        self::assertSame(1, DB::table('durable_outbox')
            ->where('event', CommercialEventContracts::INVOICE_ISSUED)
            ->whereRaw("payload->>'invoice_id' = ?", [$invoice->value])->count());
    }

    public function test_database_rejects_invoice_state_transitions_that_skip_the_lifecycle(): void
    {
        [$actor, $store] = $this->fixtures();
        $invoice = $store->createDraft($this->definition(now()->addDay()->toDateTimeImmutable()),
            $actor, 'create invoice before transition graph check');

        try {
            DB::transaction(static function () use ($invoice): void {
                DB::table('commercial_invoices')->where('id', $invoice->value)->update([
                    'state' => 'paid', 'revision' => 2,
                ]);
            });
            self::fail('The database accepted a Draft to Paid transition.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('Commercial invoice transition is unavailable', $exception->getMessage());
        }

        self::assertSame('draft', $store->snapshot($invoice)['state']);
        self::assertSame(1, $store->snapshot($invoice)['revision']);
    }

    public function test_database_rejects_transitions_from_paid_invoices_even_with_a_new_revision(): void
    {
        [$actor, $store] = $this->fixtures();
        $lines = $this->lines();
        $lines[0]['amount_minor'] = 0;
        $invoice = $store->createDraft(new CommercialInvoiceDefinition('main-portal:direct',
            'commercial-account:invoice-1', 'INR', now()->addDay()->toDateTimeImmutable(), $lines,
            new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture', 'billing:fixture', 'tax:fixture')),
            $actor, 'create invoice before terminal transition check');
        self::assertSame(2, $store->issue($invoice, 1, $actor, 'issue invoice before terminal transition check'));
        self::assertSame(3, $store->snapshot($invoice)['revision']);

        try {
            DB::transaction(static function () use ($invoice): void {
                DB::table('commercial_invoices')->where('id', $invoice->value)->update([
                    'state' => 'open', 'revision' => 4,
                ]);
            });
            self::fail('The database accepted a transition from Paid.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('Commercial invoice transition is unavailable', $exception->getMessage());
        }

        self::assertSame('paid', $store->snapshot($invoice)['state']);
        self::assertSame(3, $store->snapshot($invoice)['revision']);
    }

    public function test_database_rejects_revision_changes_without_a_state_transition(): void
    {
        [$actor, $store] = $this->fixtures();
        $invoice = $store->createDraft($this->definition(now()->addDay()->toDateTimeImmutable()),
            $actor, 'create invoice before revision-only transition check');

        try {
            DB::transaction(static function () use ($invoice): void {
                DB::table('commercial_invoices')->where('id', $invoice->value)->update([
                    'revision' => 2,
                ]);
            });
            self::fail('The database accepted a revision change without a state transition.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('Commercial invoice revision requires a state transition',
                $exception->getMessage());
        }

        self::assertSame('draft', $store->snapshot($invoice)['state']);
        self::assertSame(1, $store->snapshot($invoice)['revision']);
    }

    public function test_rejects_persisted_invoice_lines_that_do_not_match_the_canonical_snapshot(): void
    {
        [$actor, $store] = $this->fixtures();
        $invoice = $store->createDraft($this->definition(new DateTimeImmutable('2028-06-01T00:00:00+00:00')),
            $actor, 'create invoice before snapshot integrity check');
        $this->insertExtraDraftLine($invoice);

        $this->expectExceptionMessage('Commercial invoice snapshot integrity check failed.');
        $store->snapshot($invoice);
    }

    public function test_database_rejects_invoice_line_snapshot_that_disagrees_with_line_columns(): void
    {
        [$actor] = $this->fixtures();
        $invoice = (new CommercialInvoiceStore($this))->createDraft(
            $this->definition(new DateTimeImmutable('2028-06-01T00:00:00+00:00')),
            $actor,
            'create invoice before database line binding check',
        );
        $line = [
            'line_reference' => 'line:second', 'source_reference' => 'order:second',
            'product_reference' => 'customer.addon', 'product_version' => 1,
            'price_reference' => 'price:extra', 'quantity' => 1, 'amount_minor' => 100,
        ];
        $snapshot = $line;
        $snapshot['source_reference'] = 'order:forged';

        $this->expectException(QueryException::class);
        DB::table('commercial_invoice_lines')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'invoice_id' => $invoice->value,
            ...$line, 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function test_database_rejects_invoice_snapshot_that_disagrees_with_invoice_columns(): void
    {
        [$actor] = $this->fixtures();
        $definition = $this->definition(new DateTimeImmutable('2028-06-01T00:00:00.123456+00:00'));
        $snapshot = json_decode($definition->canonicalSnapshot(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);
        self::assertIsInt($snapshot['total_minor'] ?? null);
        $snapshot['total_minor']++;

        $this->expectException(QueryException::class);
        DB::table('commercial_invoices')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'context_reference' => $definition->contextReference,
            'commercial_account_reference' => $definition->commercialAccountReference,
            'seller_reference' => $definition->responsibility->sellerReference,
            'issuer_reference' => $definition->responsibility->issuerReference,
            'billing_party_reference' => $definition->responsibility->billingPartyReference,
            'tax_context_reference' => $definition->responsibility->taxContextReference,
            'currency' => $definition->currency,
            'due_at' => $definition->dueAt,
            'total_minor' => $definition->totalMinor(),
            'state' => 'draft', 'revision' => 1,
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'actor_reference' => $actor->value, 'reason' => 'reject mismatched invoice snapshot',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_database_rejects_issue_when_invoice_line_set_differs_even_if_total_matches(): void
    {
        [$actor] = $this->fixtures();
        $definition = $this->definition(new DateTimeImmutable('2028-06-01T00:00:00+00:00'));
        $invoice = CanonicalIdentifier::generate();
        DB::table('commercial_invoices')->insert([
            'id' => $invoice->value,
            'context_reference' => $definition->contextReference,
            'commercial_account_reference' => $definition->commercialAccountReference,
            'seller_reference' => $definition->responsibility->sellerReference,
            'issuer_reference' => $definition->responsibility->issuerReference,
            'billing_party_reference' => $definition->responsibility->billingPartyReference,
            'tax_context_reference' => $definition->responsibility->taxContextReference,
            'currency' => $definition->currency, 'due_at' => $definition->dueAt,
            'total_minor' => $definition->totalMinor(), 'state' => 'draft', 'revision' => 1,
            'snapshot' => $definition->canonicalSnapshot(), 'actor_reference' => $actor->value,
            'reason' => 'create balanced invoice with substituted lines', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $first = $this->lines()[0];
        $first['amount_minor'] = 1000;
        $second = [...$first, 'line_reference' => 'line:second', 'source_reference' => 'order:second',
            'amount_minor' => 500];
        foreach ([$first, $second] as $line) {
            DB::table('commercial_invoice_lines')->insert([
                'id' => CanonicalIdentifier::generate()->value, 'invoice_id' => $invoice->value,
                ...$line, 'snapshot' => json_encode($line, JSON_THROW_ON_ERROR), 'created_at' => now(),
            ]);
        }

        $this->expectException(QueryException::class);
        DB::table('commercial_invoices')->where('id', $invoice->value)
            ->update(['state' => 'open', 'revision' => 2, 'updated_at' => now()]);
    }

    public function test_rejects_corrupt_invoice_line_replays_and_issue_without_changing_state(): void
    {
        [$actor, $store] = $this->fixtures();
        $definition = $this->definition(new DateTimeImmutable('2028-06-01T00:00:00+00:00'));
        $invoice = $store->createDraft($definition, $actor, 'create invoice before integrity transition check');
        $this->insertExtraDraftLine($invoice);

        try {
            $store->createDraft($definition, $actor, 'reject corrupted invoice replay');
            self::fail('A corrupted invoice replay was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial invoice snapshot integrity check failed.', $exception->getMessage());
        }
        try {
            $store->issue($invoice, 1, $actor, 'reject issue of corrupted invoice');
            self::fail('A corrupted invoice was issued.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial invoice snapshot integrity check failed.', $exception->getMessage());
        }
        self::assertSame('draft', DB::table('commercial_invoices')->where('id', $invoice->value)->value('state'));
        self::assertSame(1, DB::table('commercial_invoice_history')->where('invoice_id', $invoice->value)->count());
    }

    private function insertExtraDraftLine(CanonicalIdentifier $invoice): void
    {
        $line = [
            'line_reference' => 'line:extra', 'source_reference' => 'order:extra',
            'product_reference' => 'customer.addon', 'product_version' => 1,
            'price_reference' => 'price:extra', 'quantity' => 1, 'amount_minor' => 100,
        ];
        DB::table('commercial_invoice_lines')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'invoice_id' => $invoice->value,
            ...$line, 'snapshot' => json_encode($line, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function test_exact_invoice_creation_replay_returns_the_existing_invoice_after_issue(): void
    {
        [$actor, $store] = $this->fixtures();
        $definition = $this->definition(new DateTimeImmutable('2028-06-01T00:00:00+00:00'));
        $invoice = $store->createDraft($definition, $actor, 'create invoice for exact replay');
        $store->issue($invoice, 1, $actor, 'issue invoice before exact replay');

        $replayed = $store->createDraft($definition, $actor, 'replay invoice after issue');

        self::assertSame($invoice->value, $replayed->value);
        self::assertSame('open', $store->snapshot($invoice)['state']);
        self::assertSame(1, DB::table('commercial_invoices')->count());
        self::assertSame(1, DB::table('commercial_invoice_lines')->where('invoice_id', $invoice->value)->count());
        self::assertSame(2, DB::table('commercial_invoice_history')->where('invoice_id', $invoice->value)->count());
        self::assertSame(2, count(array_filter($this->operations,
            static fn (string $operation): bool => $operation === 'commercial_invoices.create')));
    }

    public function test_exact_invoice_creation_replay_rechecks_current_authority(): void
    {
        [$actor, $store] = $this->fixtures();
        $definition = $this->definition(new DateTimeImmutable('2028-06-01T00:00:00+00:00'));
        $invoice = $store->createDraft($definition, $actor, 'create invoice before denied replay');
        $this->deniedOperation = 'commercial_invoices.create';

        try {
            $store->createDraft($definition, $actor, 'deny invoice replay under changed authority');
            self::fail('An exact invoice replay bypassed current creation authority.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial invoice creation denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;

        self::assertSame($invoice->value, DB::table('commercial_invoices')->value('id'));
        self::assertSame(1, DB::table('commercial_invoices')->count());
        self::assertSame(1, DB::table('commercial_invoice_history')->where('invoice_id', $invoice->value)->count());
    }

    public function test_rejects_unbound_accounts_future_due_dates_and_duplicate_lines(): void
    {
        [$actor, $store] = $this->fixtures();
        try {
            $store->createDraft(new CommercialInvoiceDefinition('main-portal:direct', 'commercial-account:missing',
                'INR', new DateTimeImmutable('2028-01-01T00:00:00+00:00'), $this->lines(),
                new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture', 'billing:fixture', 'tax:fixture')), $actor,
                'reject unbound invoice account');
            self::fail('An invoice for an unavailable account was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial invoice account context is unavailable.', $exception->getMessage());
        }

        $invoice = $store->createDraft($this->definition(new DateTimeImmutable('2099-01-01T00:00:00+00:00')),
            $actor, 'create future invoice');
        $store->issue($invoice, 1, $actor, 'issue future invoice');
        $this->expectExceptionMessage('not past due');
        $store->markPastDue($invoice, 2, $actor, 'reject early past due state');
    }

    public function test_governed_void_is_terminal(): void
    {
        [$actor, $store] = $this->fixtures();
        $invoice = $store->createDraft($this->definition(new DateTimeImmutable('2099-01-01T00:00:00+00:00')),
            $actor, 'create voidable invoice');
        $store->void($invoice, 1, new CommercialInvoiceGovernanceEvidence('basis:approved-void'), $actor,
            'void before issue under approved basis');
        $this->expectExceptionMessage('Commercial invoice transition is unavailable.');
        $store->issue($invoice, 2, $actor, 'reject void invoice revival');
    }

    public function test_uncollectible_recovery_derives_open_state_from_current_facts(): void
    {
        [$actor, $store] = $this->fixtures();
        $invoice = $store->createDraft($this->definition(new DateTimeImmutable('2099-01-01T00:00:00+00:00')),
            $actor, 'create recoverable invoice');
        $store->issue($invoice, 1, $actor, 'issue recoverable invoice');
        $store->markUncollectible($invoice, 2, new CommercialInvoiceGovernanceEvidence('basis:collection-review'), $actor,
            'classify invoice uncollectible');
        $store->reopenUncollectible($invoice, 3, new CommercialInvoiceGovernanceEvidence('basis:recovery-review'), $actor,
            'reopen invoice after recovery review');
        self::assertSame('open', $store->snapshot($invoice)['state']);
    }

    /** @return array{CanonicalIdentifier,CommercialInvoiceStore} */
    private function fixtures(): array
    {
        $actor = CanonicalIdentifier::generate();
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:invoice-1', 'main-portal:direct',
        ), $actor, 'register invoice commercial account');

        return [$actor, new CommercialInvoiceStore($this)];
    }

    private function definition(DateTimeImmutable $dueAt): CommercialInvoiceDefinition
    {
        return new CommercialInvoiceDefinition('main-portal:direct', 'commercial-account:invoice-1', 'INR',
            $dueAt, $this->lines(),
            new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture', 'billing:fixture', 'tax:fixture'));
    }

    /** @return list<array{line_reference:string,source_reference:string,product_reference:string,product_version:int,price_reference:string,quantity:int,amount_minor:int}> */
    private function lines(): array
    {
        return [[
            'line_reference' => 'line:one', 'source_reference' => 'order:one',
            'product_reference' => 'customer.base', 'product_version' => 1,
            'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 1500,
        ]];
    }
}
