<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialEventContracts;
use App\Application\Commercial\CommercialLedgerCorrectionDefinition;
use App\Application\Commercial\CommercialLedgerPeriodGovernanceBinding;
use App\Application\Commercial\CommercialLedgerPostingDefinition;
use App\Application\Commercial\CommercialLedgerStore;
use App\Application\Commercial\DatabaseCommercialLedgerPeriodGovernanceEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialLedgerPeriodGovernanceEvidenceVerifier;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialLedgerPeriodGovernanceEvidenceVerifier;
use Tests\Support\AcceptingCommercialLedgerPostingContractVerifier;
use Tests\TestCase;

final class CommercialLedgerPostingTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private ?string $lastOperation = null;

    private ?string $deniedOperation = null;

    private ?AcceptingCommercialLedgerPostingContractVerifier $postingContracts = null;

    private ?AcceptingCommercialLedgerPeriodGovernanceEvidenceVerifier $periodGovernance = null;

    public function test_ledger_operations_reject_control_characters_and_malformed_utf8_in_audit_reasons(): void
    {
        $store = new CommercialLedgerStore($this);
        $actor = CanonicalIdentifier::generate();
        foreach (["line\nbreak", "line\rbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $store->openPeriod('commercial-account:ledger-1', 'period:2028',
                    new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2029-01-01T00:00:00Z'),
                    $actor, $reason);
                self::fail('An invalid ledger audit reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial ledger reason is unavailable.', $exception->getMessage());
            }
        }
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial ledger posting denied.');
        }
        $this->lastOperation = $operation;
    }

    public function test_posts_an_immutable_balanced_journal_and_replays_idempotently(): void
    {
        [$actor, $store] = $this->fixtures();
        $definition = $this->definition();
        $journal = $store->post($definition, $actor, 'post approved balanced source event');
        $attempt = DB::table('execution_attempts')->where('owner', 'commercial')
            ->where('operation', 'commercial.ledger.post')
            ->where('context_key', 'ledger:'.hash('sha256', $definition->contextReference))
            ->where('request_key', $definition->idempotencyKey)->first();
        self::assertNotNull($attempt);
        self::assertSame('committed', $attempt->status);
        $outbox = DB::table('durable_outbox')->where('attempt_id', $attempt->id)
            ->where('owner', 'commercial')->where('event', CommercialEventContracts::LEDGER_JOURNAL_POSTED)
            ->get();
        self::assertCount(1, $outbox);
        self::assertSame([
            'journal_id' => $journal->value,
            'source_event_reference' => $definition->sourceEventReference,
        ], json_decode($outbox->first()->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertNotNull($this->postingContracts);
        self::assertContains('original:'.$definition->sourceEventReference, $this->postingContracts->verified);
        self::assertSame(2, DB::table('commercial_ledger_entries')->where('journal_id', $journal->value)->count());
        self::assertEqualsCanonicalizing(['drafted', 'posted'],
            DB::table('commercial_ledger_history')->where('journal_id', $journal->value)->pluck('action')->all());
        self::assertSame($definition->currencyCode, DB::table('commercial_ledger_journals')
            ->where('id', $journal->value)->value('currency_code'));
        $snapshot = DB::table('commercial_ledger_journals')->where('id', $journal->value)->value('snapshot');
        self::assertIsString($snapshot);
        $decodedSnapshot = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decodedSnapshot);
        self::assertSame($definition->currencyCode,
            $decodedSnapshot['currency_code'] ?? null);

        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'close the period after the original posting');
        $this->deniedOperation = 'commercial_ledger_journals.post';
        try {
            $store->post($definition, $actor, 'deny journal replay after close');
            self::fail('An unauthorized journal replay returned the existing journal.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        $replayed = $store->post($definition, $actor, 'replay approved source event');
        self::assertSame($journal->value, $replayed->value);
        self::assertSame(1, DB::table('durable_outbox')->where('attempt_id', $attempt->id)
            ->where('event', CommercialEventContracts::LEDGER_JOURNAL_POSTED)->count());
    }

    public function test_journal_draft_is_unposted_and_can_be_posted_only_after_revalidation(): void
    {
        [$actor, $store] = $this->fixtures();
        $definition = $this->definition();
        $draft = $store->createDraft($definition, $actor, 'prepare approved commercial journal');
        self::assertSame($draft->value,
            $store->createDraft($definition, $actor, 'replay prepared commercial journal')->value);
        DB::statement('SET CONSTRAINTS commercial_journal_requires_history IMMEDIATE');
        DB::statement('SET CONSTRAINTS commercial_journal_requires_history DEFERRED');

        self::assertSame('draft', DB::table('commercial_ledger_journals')->where('id', $draft->value)->value('state'));
        self::assertSame(['drafted'], DB::table('commercial_ledger_history')->where('journal_id', $draft->value)
            ->pluck('action')->all());

        $posted = $store->post($definition, $actor, 'post prepared commercial journal');
        self::assertSame($draft->value, $posted->value);
        self::assertSame('posted', DB::table('commercial_ledger_journals')->where('id', $draft->value)->value('state'));
        self::assertEqualsCanonicalizing(['drafted', 'posted'],
            DB::table('commercial_ledger_history')->where('journal_id', $draft->value)->pluck('action')->all());
        self::assertSame(1, DB::table('durable_outbox')
            ->where('event', CommercialEventContracts::LEDGER_JOURNAL_POSTED)
            ->whereRaw("payload->>'journal_id' = ?", [$draft->value])->count());
    }

    public function test_only_an_authorized_draft_can_be_discarded_and_terminal_journals_cannot_be_reused(): void
    {
        [$actor, $store] = $this->fixtures();
        $definition = $this->definition();
        $draft = $store->createDraft($definition, $actor, 'prepare a journal for review');
        $this->deniedOperation = 'commercial_ledger_journals.discard_draft';

        try {
            $store->discardDraft($draft, $actor, 'discard rejected journal');
            self::fail('An unauthorized journal discard was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting denied.', $exception->getMessage());
        }
        self::assertSame('draft', DB::table('commercial_ledger_journals')->where('id', $draft->value)->value('state'));

        $this->deniedOperation = null;
        $store->discardDraft($draft, $actor, 'discard reviewed journal');
        $store->discardDraft($draft, $actor, 'discard reviewed journal');
        DB::statement('SET CONSTRAINTS commercial_journal_requires_history IMMEDIATE');
        DB::statement('SET CONSTRAINTS commercial_journal_requires_history DEFERRED');
        self::assertSame('discarded', DB::table('commercial_ledger_journals')->where('id', $draft->value)->value('state'));
        self::assertEqualsCanonicalizing(['drafted', 'discarded'],
            DB::table('commercial_ledger_history')->where('journal_id', $draft->value)->pluck('action')->all());

        try {
            $store->post($definition, $actor, 'reject posting after discard');
            self::fail('A discarded journal was posted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger journal is terminal and cannot be posted.', $exception->getMessage());
        }
    }

    public function test_draft_posting_revalidates_the_financial_period_before_transition(): void
    {
        [$actor, $store] = $this->fixtures();
        $definition = $this->definition();
        $draft = $store->createDraft($definition, $actor, 'prepare pending period journal');
        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'close period before pending journal posting');

        try {
            $store->post($definition, $actor, 'reject posting into closed period');
            self::fail('A draft posted after its financial period closed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger period is unavailable for posting.', $exception->getMessage());
        }
        self::assertSame('draft', DB::table('commercial_ledger_journals')->where('id', $draft->value)->value('state'));
        self::assertSame(1, DB::table('commercial_ledger_history')->where('journal_id', $draft->value)
            ->where('action', 'drafted')->count());
        self::assertSame(0, DB::table('commercial_ledger_history')->where('journal_id', $draft->value)
            ->where('action', 'posted')->count());
    }

    public function test_posted_journal_state_cannot_be_reopened_or_discarded(): void
    {
        [$actor, $store] = $this->fixtures();
        $journal = $store->post($this->definition(), $actor, 'post immutable journal');

        try {
            DB::table('commercial_ledger_journals')->where('id', $journal->value)->update(['state' => 'draft']);
            self::fail('A posted journal was reopened.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('history-backed Draft terminal transition', $exception->getMessage());
        }
        self::assertSame('posted', DB::table('commercial_ledger_journals')->where('id', $journal->value)->value('state'));
    }

    public function test_posting_fails_closed_without_a_verified_source_event_and_template(): void
    {
        [$actor] = $this->fixtures();
        $store = new CommercialLedgerStore($this);

        try {
            $store->post($this->definition(), $actor, 'reject unverified source event');
            self::fail('A balanced journal posted without a verified source event and template.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger source-event posting contract is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_ledger_journals')->count());
        self::assertSame(0, DB::table('execution_attempts')->where('owner', 'commercial')
            ->where('operation', 'commercial.ledger.post')->count());
        self::assertSame(0, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::LEDGER_JOURNAL_POSTED)->count());
    }

    public function test_rejects_a_source_event_replayed_with_a_different_idempotency_key(): void
    {
        [$actor, $store] = $this->fixtures();
        $store->post($this->definition(), $actor, 'post source event');
        $conflict = new CommercialLedgerPostingDefinition('commercial-account:ledger-1', 'period:2028',
            'INR', 'event:invoice-1', 'key:invoice-1-second-key',
            new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-01-01T00:00:00Z'), [
                ['line_reference' => 'line:debit', 'account_reference' => 'account:receivable',
                    'side' => 'debit', 'amount_minor' => 1000],
                ['line_reference' => 'line:credit', 'account_reference' => 'account:revenue',
                    'side' => 'credit', 'amount_minor' => 1000],
            ]);

        try {
            $store->post($conflict, $actor, 'reject duplicate source event');
            self::fail('A source event was posted twice under different idempotency keys.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Commercial ledger source event is already posted.', $error->getMessage());
        }
        self::assertSame(1, DB::table('commercial_ledger_journals')->count());
    }

    public function test_posting_history_is_required_and_seals_the_entry_set(): void
    {
        [$actor, $store] = $this->fixtures();
        $journal = $store->post($this->definition(), $actor, 'seal journal');
        DB::statement('SET CONSTRAINTS commercial_journal_requires_history IMMEDIATE');
        DB::statement('SET CONSTRAINTS commercial_journal_requires_history DEFERRED');
        try {
            DB::transaction(static function () use ($journal): void {
                DB::table('commercial_ledger_entries')->insert([
                    'id' => CanonicalIdentifier::generate()->value, 'journal_id' => $journal->value,
                    'line_reference' => 'line:late', 'account_reference' => 'account:receivable',
                    'side' => 'debit', 'amount_minor' => 1, 'created_at' => now(),
                ]);
            });
            self::fail('Posted journal accepted a late line.');
        } catch (QueryException $error) {
            self::assertStringContainsString('Commercial ledger entry is unavailable', $error->getMessage());
        }
        self::assertSame(2, DB::table('commercial_ledger_entries')->where('journal_id', $journal->value)->count());
    }

    public function test_rejects_unbalanced_postings_unknown_accounts_closed_periods_and_conflicts(): void
    {
        [$actor, $store] = $this->fixtures();
        try {
            new CommercialLedgerPostingDefinition('commercial-account:ledger-1', 'period:2028',
                'INR', 'event:unbalanced', 'key:unbalanced',
                new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-01-01T00:00:00Z'), [
                    ['line_reference' => 'line:debit', 'account_reference' => 'account:receivable',
                        'side' => 'debit', 'amount_minor' => 1000],
                    ['line_reference' => 'line:credit', 'account_reference' => 'account:revenue',
                        'side' => 'credit', 'amount_minor' => 900],
                ]);
            self::fail('An unbalanced posting was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting is not balanced.', $exception->getMessage());
        }

        try {
            $store->post(new CommercialLedgerPostingDefinition('commercial-account:ledger-1', 'period:2028',
                'INR', 'event:unknown-account', 'key:unknown-account',
                new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-01-01T00:00:00Z'), [
                    ['line_reference' => 'line:debit', 'account_reference' => 'account:missing',
                        'side' => 'debit', 'amount_minor' => 1000],
                    ['line_reference' => 'line:credit', 'account_reference' => 'account:revenue',
                        'side' => 'credit', 'amount_minor' => 1000],
                ]), $actor, 'reject unknown ledger account');
            self::fail('A posting with an unknown account was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger account is unavailable for posting.', $exception->getMessage());
        }

        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor, 'close reviewed commercial period');
        try {
            $store->post($this->definition(), $actor, 'reject closed-period posting');
            self::fail('A closed period accepted a posting.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger period is unavailable for posting.', $exception->getMessage());
        }
    }

    public function test_commercial_ledger_rejects_currency_outside_the_approved_inr_scope(): void
    {
        [$actor, $store] = $this->fixtures();
        try {
            $store->registerAccount('commercial-account:ledger-1', 'account:out-of-scope', 'USD', $actor,
                'reject unapproved currency scope');
            self::fail('A non-INR commercial ledger account was registered.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger currency is unavailable.', $exception->getMessage());
        }
        try {
            new CommercialLedgerPostingDefinition('commercial-account:ledger-1', 'period:2028', 'USD',
                'event:out-of-scope-currency', 'key:out-of-scope-currency',
                new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-01-01T00:00:00Z'), [
                    ['line_reference' => 'line:debit', 'account_reference' => 'account:receivable',
                        'side' => 'debit', 'amount_minor' => 1000],
                    ['line_reference' => 'line:credit', 'account_reference' => 'account:revenue',
                        'side' => 'credit', 'amount_minor' => 1000],
                ]);
            self::fail('A non-INR commercial journal was constructed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger currency is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_ledger_accounts')
            ->where('stable_reference', 'account:out-of-scope')->count());
    }

    public function test_an_unposted_legacy_account_needs_explicit_inr_binding_before_use(): void
    {
        [$actor, $store] = $this->fixtures();
        $legacyAccount = CanonicalIdentifier::generate();
        DB::table('commercial_ledger_accounts')->insert([
            'id' => $legacyAccount->value,
            'context_reference' => 'commercial-account:ledger-1',
            'stable_reference' => 'account:legacy-unbound',
            'currency_code' => null,
            'actor_reference' => $actor->value,
            'reason' => 'legacy test fixture without currency',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        self::assertSame($legacyAccount->value, $store->registerAccount('commercial-account:ledger-1',
            'account:legacy-unbound', 'INR', $actor, 'bind explicit INR currency to unused account')->value);
        self::assertSame('INR', DB::table('commercial_ledger_accounts')->where('id', $legacyAccount->value)
            ->value('currency_code'));
    }

    public function test_bound_ledger_account_identity_rejects_direct_database_updates(): void
    {
        $this->fixtures();
        $account = DB::table('commercial_ledger_accounts')->where('stable_reference', 'account:receivable')
            ->first(['id']);
        self::assertIsObject($account);

        $this->expectException(QueryException::class);
        DB::table('commercial_ledger_accounts')->where('id', $account->id)->update([
            'stable_reference' => 'account:renamed',
        ]);
    }

    public function test_ledger_account_identity_rejects_direct_database_deletes(): void
    {
        $this->fixtures();
        $account = DB::table('commercial_ledger_accounts')->where('stable_reference', 'account:receivable')
            ->first(['id']);
        self::assertIsObject($account);

        $this->expectException(QueryException::class);
        DB::table('commercial_ledger_accounts')->where('id', $account->id)->delete();
    }

    public function test_ledger_account_identity_rejects_direct_database_truncation(): void
    {
        $this->fixtures();

        $this->expectException(QueryException::class);
        DB::table('commercial_ledger_accounts')->truncate();
    }

    public function test_accounting_cutoff_and_source_time_are_independent_and_period_replays_compare_instants(): void
    {
        [$actor, $store] = $this->fixtures();
        $context = 'commercial-account:ledger-1';
        $period = $store->openPeriod($context, 'period:2028', new DateTimeImmutable('2028-01-01T05:30:00+05:30'),
            new DateTimeImmutable('2029-01-01T00:00:00Z'), $actor, 'replay equivalent interval');
        self::assertSame(1, DB::table('commercial_ledger_period_history')->where('period_id', $period->value)->count());
        $posting = fn (string $date) => new CommercialLedgerPostingDefinition(
            $context, 'period:2028', 'INR', 'event:late', 'key:late', new DateTimeImmutable('2027-12-31T23:59:59Z'),
            new DateTimeImmutable($date), $this->definition()->entries,
        );
        foreach (['2027-12-31T23:59:59.999999Z', '2029-01-01T00:00:00Z'] as $outside) {
            try {
                $store->post($posting($outside), $actor, 'deny invalid date');
                self::fail('Posting occurred outside the financial period.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('outside the financial period', $error->getMessage());
            }
        }
        $journal = $store->post($posting('2028-01-01T00:00:00Z'), $actor, 'approved late posting');
        self::assertSame('2027-12-31T23:59:59+00:00', DB::table('commercial_ledger_journals')
            ->where('id', $journal->value)->value('snapshot->event_at'));
    }

    public function test_reopens_a_closed_period_with_an_immutable_audited_transition(): void
    {
        [$actor, $store] = $this->fixtures();
        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'close reviewed commercial period');
        $this->deniedOperation = 'commercial_ledger_periods.close';
        try {
            $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
                'close reviewed commercial period');
            self::fail('An unauthorized ledger period close replay returned success.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'close reviewed commercial period');
        $approvalRequest = CanonicalIdentifier::generate();
        $store->reopenPeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'reopen approved late-posting period', $approvalRequest);
        $this->deniedOperation = 'commercial_ledger_periods.reopen';
        try {
            $store->reopenPeriod('commercial-account:ledger-1', 'period:2028', $actor,
                'reopen approved late-posting period', $approvalRequest);
            self::fail('An unauthorized ledger period reopen replay returned success.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        $store->reopenPeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'reopen approved late-posting period', $approvalRequest);
        try {
            $store->reopenPeriod('commercial-account:ledger-1', 'period:2028', $actor,
                'reopen approved late-posting period', CanonicalIdentifier::generate());
            self::fail('A replay with a different Approval request identity returned success.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial financial period reopening approval is unavailable.',
                $exception->getMessage());
        }

        $periodId = DB::table('commercial_ledger_periods')
            ->where('context_reference', 'commercial-account:ledger-1')
            ->where('stable_reference', 'period:2028')->value('id');
        self::assertSame('open', DB::table('commercial_ledger_periods')->where('id', $periodId)->value('state'));
        $actions = DB::table('commercial_ledger_period_history')->where('period_id', $periodId)
            ->pluck('action')->all();
        sort($actions);
        self::assertSame(['closed', 'opened', 'reopened'], $actions);
        self::assertSame(3, DB::table('commercial_ledger_period_history')->where('period_id', $periodId)->count());
        self::assertSame('commercial_ledger_periods.reopen', $this->lastOperation);
    }

    public function test_database_period_reopening_verifier_requires_the_exact_current_approval_request(): void
    {
        [$actor, $store] = $this->fixtures();
        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'close before exact reopening approval');
        $period = DB::table('commercial_ledger_periods')
            ->where('context_reference', 'commercial-account:ledger-1')
            ->where('stable_reference', 'period:2028')->first();
        self::assertNotNull($period);
        $periodId = DatabaseRow::string($period, 'id');
        $contextReference = DatabaseRow::string($period, 'context_reference');
        $periodReference = DatabaseRow::string($period, 'stable_reference');
        $startsAt = new DateTimeImmutable(DatabaseRow::string($period, 'starts_at'));
        $endsAt = new DateTimeImmutable(DatabaseRow::string($period, 'ends_at'));
        $approvalRequest = CanonicalIdentifier::generate();
        $binding = new CommercialLedgerPeriodGovernanceBinding(
            'reopen', CanonicalIdentifier::fromString($periodId), $contextReference,
            $periodReference, 'closed', $startsAt, $endsAt, $actor, 'reopen under approved late-posting review',
            $approvalRequest,
        );
        $payload = $binding->toArray();
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $requestKey = hash('sha256', 'ledger-reopen-request:'.$approvalRequest->value);
        $requestFingerprint = hash('sha256', 'ledger-reopen-fingerprint:'.$approvalRequest->value);
        $payloadHash = hash('sha256', $payloadJson);
        DB::table('approval_requests')->insert([
            'id' => $approvalRequest->value,
            'request_key' => $requestKey,
            'governing_entity' => $binding->contextReference,
            'account_context' => $binding->contextReference,
            'business_context' => $binding->contextReference,
            'operation' => 'commercial_ledger_periods.reopen',
            'target_reference' => $binding->period->value,
            'requester_reference' => $actor->value,
            'beneficiary_references' => json_encode([], JSON_THROW_ON_ERROR),
            'frozen_payload' => $payloadJson,
            'payload_hash' => $payloadHash,
            'request_fingerprint' => $requestFingerprint,
            'current_stage_key' => 'ledger-period-reopen:review',
            'frozen_requirements' => json_encode([], JSON_THROW_ON_ERROR),
            'frozen_candidates' => json_encode([], JSON_THROW_ON_ERROR),
            'frozen_contract' => json_encode([
                'identity' => 'commercial_ledger_periods.reopen',
                'target' => $binding->period->value,
                'business_context' => $binding->contextReference,
                'governing_entity' => $binding->contextReference,
                'request_key' => $requestKey,
                'payload_hash' => $payloadHash,
                'request_fingerprint' => $requestFingerprint,
            ], JSON_THROW_ON_ERROR),
            'valid_from' => now()->subMinute(),
            'valid_until' => now()->addHour(),
            'state' => 'approved',
            'execution_control' => 'ready',
            'current_stage' => 0,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $verifier = new DatabaseCommercialLedgerPeriodGovernanceEvidenceVerifier;
        $evidence = DB::transaction(fn (): string => $verifier->verify($binding));
        self::assertSame('approval-request:'.$approvalRequest->value.':sha256:'
            .hash('sha256', 'ledger-reopen-fingerprint:'.$approvalRequest->value), $evidence);

        $mismatch = new CommercialLedgerPeriodGovernanceBinding(
            'reopen', CanonicalIdentifier::fromString($periodId), $contextReference,
            $periodReference, 'closed', $startsAt, $endsAt, $actor, 'changed reopening reason', $approvalRequest,
        );
        try {
            DB::transaction(fn (): string => $verifier->verify($mismatch));
            self::fail('A reopening approval for different frozen terms was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial financial period reopening approval is unavailable.',
                $exception->getMessage());
        }

        $otherRequester = CanonicalIdentifier::generate();
        $otherRequest = CanonicalIdentifier::generate();
        $otherRequestKey = hash('sha256', 'ledger-reopen-request:'.$otherRequest->value);
        $otherFingerprint = hash('sha256', 'ledger-reopen-fingerprint:'.$otherRequest->value);
        $otherContract = [
            'identity' => 'commercial_ledger_periods.reopen',
            'target' => $binding->period->value,
            'business_context' => $binding->contextReference,
            'governing_entity' => $binding->contextReference,
            'request_key' => $otherRequestKey,
            'payload_hash' => $payloadHash,
            'request_fingerprint' => $otherFingerprint,
        ];
        DB::table('approval_requests')->insert([
            'id' => $otherRequest->value,
            'request_key' => $otherRequestKey,
            'governing_entity' => $binding->contextReference,
            'account_context' => $binding->contextReference,
            'business_context' => $binding->contextReference,
            'operation' => 'commercial_ledger_periods.reopen',
            'target_reference' => $binding->period->value,
            'requester_reference' => $otherRequester->value,
            'beneficiary_references' => json_encode([], JSON_THROW_ON_ERROR),
            'frozen_payload' => $payloadJson,
            'payload_hash' => $payloadHash,
            'request_fingerprint' => $otherFingerprint,
            'current_stage_key' => 'ledger-period-reopen:review',
            'frozen_requirements' => json_encode([], JSON_THROW_ON_ERROR),
            'frozen_candidates' => json_encode([], JSON_THROW_ON_ERROR),
            'frozen_contract' => json_encode($otherContract, JSON_THROW_ON_ERROR),
            'valid_from' => now()->subMinute(),
            'valid_until' => now()->addHour(),
            'state' => 'approved',
            'execution_control' => 'ready',
            'current_stage' => 0,
            'approved_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $differentRequesterBinding = new CommercialLedgerPeriodGovernanceBinding(
            'reopen', CanonicalIdentifier::fromString($periodId), $contextReference,
            $periodReference, 'closed', $startsAt, $endsAt, $actor,
            'reopen under approved late-posting review', $otherRequest,
        );
        try {
            DB::transaction(fn (): string => $verifier->verify($differentRequesterBinding));
            self::fail('A reopening approval requested by a different actor was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial financial period reopening approval is unavailable.',
                $exception->getMessage());
        }

        self::assertNotNull($this->postingContracts);
        $reopeningStore = new CommercialLedgerStore($this, $this->postingContracts, $verifier);
        $reopeningStore->reopenPeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'reopen under approved late-posting review', $approvalRequest);
        self::assertDatabaseHas('commercial_ledger_periods', [
            'id' => $binding->period->value,
            'state' => 'open',
        ]);
        $history = DB::table('commercial_ledger_period_history')->where('period_id', $binding->period->value)
            ->where('action', 'reopened')->first();
        self::assertNotNull($history);
        $historySnapshot = json_decode(DatabaseRow::string($history, 'snapshot'), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($historySnapshot)) {
            throw new InvalidArgumentException('Commercial period history snapshot is unavailable.');
        }
        self::assertSame($evidence, $historySnapshot['approval_evidence_reference'] ?? null);
    }

    public function test_period_close_and_reopen_fail_closed_without_financial_validation_or_approval_evidence(): void
    {
        [$actor, $store] = $this->fixtures();
        self::assertNotNull($this->postingContracts);
        $failClosed = new CommercialLedgerStore($this, $this->postingContracts,
            new FailClosedCommercialLedgerPeriodGovernanceEvidenceVerifier);

        try {
            $failClosed->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
                'reject closure without current financial validation');
            self::fail('A financial period closed without validation evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial financial period validation is unavailable.', $exception->getMessage());
        }
        self::assertSame('open', DB::table('commercial_ledger_periods')->where('stable_reference', 'period:2028')
            ->value('state'));

        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'close with exact validation evidence');
        try {
            $failClosed->reopenPeriod('commercial-account:ledger-1', 'period:2028', $actor,
                'reject reopening without configured approval');
            self::fail('A financial period reopened without approval evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial financial period reopening approval is unavailable.',
                $exception->getMessage());
        }
        self::assertSame('closed', DB::table('commercial_ledger_periods')->where('stable_reference', 'period:2028')
            ->value('state'));
        self::assertNotNull($this->periodGovernance);
        self::assertCount(1, $this->periodGovernance->bindings);
        self::assertSame('close', $this->periodGovernance->bindings[0]->operation);
        self::assertSame($actor->value, $this->periodGovernance->bindings[0]->actor->value);
        $history = DB::table('commercial_ledger_period_history')->where('action', 'closed')->value('snapshot');
        self::assertIsString($history);
        $snapshot = json_decode($history, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);
        self::assertSame('evidence:financial_validation:period:2028',
            $snapshot['financial_validation_evidence_reference'] ?? null);

        $store->reopenPeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'reopen with configured approval evidence');
        self::assertCount(2, $this->periodGovernance->bindings);
        self::assertSame('reopen', $this->periodGovernance->bindings[1]->operation);
        self::assertSame('evidence:configured_approval:period:2028', DB::table('commercial_ledger_period_history')
            ->where('action', 'reopened')->value('snapshot->approval_evidence_reference'));
        self::assertSame('open', DB::table('commercial_ledger_periods')->where('stable_reference', 'period:2028')
            ->value('state'));
    }

    public function test_default_period_close_validates_persisted_journals_and_keeps_reopening_fail_closed(): void
    {
        [$actor] = $this->fixtures();
        self::assertNotNull($this->postingContracts);
        $store = new CommercialLedgerStore($this, $this->postingContracts);
        $original = $store->post($this->definition(), $actor, 'post before database-validated period close');
        $correctionPosting = new CommercialLedgerPostingDefinition(
            'commercial-account:ledger-1', 'period:2028', 'INR', 'event:period-close-adjustment',
            'key:period-close-adjustment', new DateTimeImmutable('2028-01-02T00:00:00Z'),
            new DateTimeImmutable('2028-01-02T00:00:00Z'), [
                ['line_reference' => 'line:adjustment-debit', 'account_reference' => 'account:revenue',
                    'side' => 'debit', 'amount_minor' => 250],
                ['line_reference' => 'line:adjustment-credit', 'account_reference' => 'account:receivable',
                    'side' => 'credit', 'amount_minor' => 250],
            ],
        );
        $store->postCorrection(new CommercialLedgerCorrectionDefinition($original, $correctionPosting, 'adjustment'),
            $actor, 'post correction before database-validated close');

        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'close with database financial validation');

        $history = DB::table('commercial_ledger_period_history')->where('action', 'closed')->value('snapshot');
        self::assertIsString($history);
        $snapshot = json_decode($history, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);
        $evidenceReference = $snapshot['financial_validation_evidence_reference'] ?? null;
        self::assertIsString($evidenceReference);
        self::assertMatchesRegularExpression('/^financial-validation:sha256:[a-f0-9]{64}$/D',
            $evidenceReference);
        try {
            $store->reopenPeriod('commercial-account:ledger-1', 'period:2028', $actor,
                'reject reopening without configured approval');
            self::fail('A financial period reopened without configured approval evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial financial period reopening approval is unavailable.',
                $exception->getMessage());
        }
    }

    public function test_ledger_account_and_open_period_replays_recheck_current_authority(): void
    {
        [$actor, $store] = $this->fixtures();
        $this->deniedOperation = 'commercial_ledger_accounts.register';
        try {
            $store->registerAccount('commercial-account:ledger-1', 'account:receivable', 'INR', $actor,
                'deny existing ledger account replay');
            self::fail('An unauthorized ledger account replay returned the existing record.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting denied.', $exception->getMessage());
        }

        $this->deniedOperation = 'commercial_ledger_periods.open';
        try {
            $store->openPeriod('commercial-account:ledger-1', 'period:2028',
                new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'), $actor,
                'deny existing ledger period replay');
            self::fail('An unauthorized ledger period replay returned the existing record.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting denied.', $exception->getMessage());
        }
        self::assertSame(2, DB::table('commercial_ledger_accounts')->where('context_reference',
            'commercial-account:ledger-1')->count());
        self::assertSame(1, DB::table('commercial_ledger_periods')->where('context_reference',
            'commercial-account:ledger-1')->count());
    }

    public function test_financial_period_overlap_is_scoped_to_its_ledger_context(): void
    {
        [$actor, $store] = $this->fixtures();
        $context = 'commercial-account:ledger-period-test';
        $store->openPeriod($context, 'period:first',
            new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2029-01-01T00:00:00Z'),
            $actor, 'open first financial period');

        try {
            $store->openPeriod($context, 'period:overlapping',
                new DateTimeImmutable('2028-06-01T00:00:00Z'), new DateTimeImmutable('2029-06-01T00:00:00Z'),
                $actor, 'reject overlapping financial period');
            self::fail('An overlapping period opened in the same ledger context.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger period overlaps an open period.', $exception->getMessage());
        }

        $store->openPeriod('commercial-account:ledger-independent', 'period:independent',
            new DateTimeImmutable('2028-06-01T00:00:00Z'), new DateTimeImmutable('2029-06-01T00:00:00Z'),
            $actor, 'open independent financial period');
        self::assertSame(1, DB::table('commercial_ledger_periods')->where('context_reference', $context)
            ->where('state', 'open')->count());
        self::assertSame(1, DB::table('commercial_ledger_periods')->where('context_reference', 'commercial-account:ledger-independent')
            ->where('state', 'open')->count());
    }

    public function test_posts_a_linked_balanced_reversal_without_mutating_the_original_journal(): void
    {
        [$actor, $store] = $this->fixtures();
        $original = $store->post($this->definition(), $actor, 'post original commercial journal');
        $correction = $store->postCorrection(new CommercialLedgerCorrectionDefinition(
            $original,
            new CommercialLedgerPostingDefinition('commercial-account:ledger-1', 'period:2028',
                'INR', 'event:invoice-1-reversal', 'key:invoice-1-reversal',
                new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-01-01T00:00:00Z'), [
                    ['line_reference' => 'line:debit-reversal', 'account_reference' => 'account:revenue',
                        'side' => 'debit', 'amount_minor' => 1000],
                    ['line_reference' => 'line:credit-reversal', 'account_reference' => 'account:receivable',
                        'side' => 'credit', 'amount_minor' => 1000],
                ]),
            'reversal',
        ), $actor, 'post linked reversal journal');
        self::assertSame('original', DB::table('commercial_ledger_journals')->where('id', $original->value)
            ->value('journal_kind'));
        self::assertSame($original->value, DB::table('commercial_ledger_journals')->where('id', $correction->value)
            ->value('linked_journal_id'));
        self::assertSame('reversal', DB::table('commercial_ledger_journals')->where('id', $correction->value)
            ->value('journal_kind'));
        self::assertSame(2, DB::table('commercial_ledger_journals')->count());
        self::assertSame(1, DB::table('durable_outbox')
            ->where('event', CommercialEventContracts::LEDGER_JOURNAL_POSTED)
            ->whereRaw("payload->>'journal_id' = ?", [$correction->value])->count());
    }

    public function test_reversal_requires_exact_inverse_and_allows_only_identical_replay(): void
    {
        [$actor, $store] = $this->fixtures();
        $original = $store->post($this->definition(), $actor, 'post original');
        $reverse = static fn (int $amount, string $key) => new CommercialLedgerCorrectionDefinition(
            $original, new CommercialLedgerPostingDefinition('commercial-account:ledger-1', 'period:2028',
                'INR', 'event:'.$key, 'key:'.$key,
                new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-01-01T00:00:00Z'), [
                    ['line_reference' => 'line:a', 'account_reference' => 'account:revenue',
                        'side' => 'debit', 'amount_minor' => $amount],
                    ['line_reference' => 'line:b', 'account_reference' => 'account:receivable',
                        'side' => 'credit', 'amount_minor' => $amount],
                ]), 'reversal',
        );
        try {
            $store->postCorrection($reverse(999, 'wrong'), $actor, 'balanced but incomplete');
            self::fail('Mismatched reversal posted.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('does not offset', $error->getMessage());
        }
        $valid = $reverse(1000, 'valid');
        try {
            (new CommercialLedgerStore($this))->postCorrection($valid, $actor,
                'reject correction without verified posting template');
            self::fail('A correction posted without a verified posting template.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger correction posting contract is unavailable.', $exception->getMessage());
        }
        $id = $store->postCorrection($valid, $actor, 'offset original');
        self::assertNotNull($this->postingContracts);
        self::assertContains('correction:'.$original->value, $this->postingContracts->verified);
        $this->deniedOperation = 'commercial_ledger_journals.post_correction';
        try {
            $store->postCorrection($valid, $actor, 'deny correction replay');
            self::fail('An unauthorized correction replay returned the existing journal.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger posting denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame($id->value, $store->postCorrection($valid, $actor, 'retry')->value);
        try {
            $store->postCorrection($reverse(1000, 'duplicate'), $actor, 'duplicate');
            self::fail('Second reversal posted.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('already been reversed', $error->getMessage());
        }
        self::assertSame(1, DB::table('commercial_ledger_journals')->where('linked_journal_id', $original->value)->count());
        $store->closePeriod('commercial-account:ledger-1', 'period:2028', $actor,
            'close the period after the correction');
        self::assertSame($id->value, $store->postCorrection($valid, $actor,
            'replay correction after period close')->value);
        self::assertSame(1, DB::table('durable_outbox')
            ->where('event', CommercialEventContracts::LEDGER_JOURNAL_POSTED)
            ->whereRaw("payload->>'journal_id' = ?", [$id->value])->count());
    }

    public function test_one_confirmed_payment_reversal_event_can_reverse_multiple_split_allocation_journals(): void
    {
        [$actor, $store] = $this->fixtures();
        $firstOriginal = $store->post($this->definition(), $actor, 'post first allocation journal');
        $secondOriginal = $store->post(new CommercialLedgerPostingDefinition(
            'commercial-account:ledger-1', 'period:2028', 'INR', 'event:invoice-2', 'key:invoice-2',
            new DateTimeImmutable('2028-01-02T00:00:00Z'), new DateTimeImmutable('2028-01-02T00:00:00Z'), [
                ['line_reference' => 'line:debit-2', 'account_reference' => 'account:receivable',
                    'side' => 'debit', 'amount_minor' => 500],
                ['line_reference' => 'line:credit-2', 'account_reference' => 'account:revenue',
                    'side' => 'credit', 'amount_minor' => 500],
            ],
        ), $actor, 'post second allocation journal');
        $reversal = static fn (CanonicalIdentifier $original, int $amount, string $key) => new CommercialLedgerCorrectionDefinition($original, new CommercialLedgerPostingDefinition(
            'commercial-account:ledger-1', 'period:2028', 'INR', 'event:refund:shared', 'key:'.$key,
            new DateTimeImmutable('2028-01-03T00:00:00Z'), new DateTimeImmutable('2028-01-03T00:00:00Z'), [
                ['line_reference' => 'line:reversal-debit:'.$key, 'account_reference' => 'account:revenue',
                    'side' => 'debit', 'amount_minor' => $amount],
                ['line_reference' => 'line:reversal-credit:'.$key, 'account_reference' => 'account:receivable',
                    'side' => 'credit', 'amount_minor' => $amount],
            ],
        ), 'reversal');

        $firstReversal = $store->postCorrection($reversal($firstOriginal, 1000, 'first'), $actor,
            'reverse first allocation after shared refund');
        $secondReversal = $store->postCorrection($reversal($secondOriginal, 500, 'second'), $actor,
            'reverse second allocation after shared refund');

        self::assertSame($firstOriginal->value, DB::table('commercial_ledger_journals')
            ->where('id', $firstReversal->value)->value('linked_journal_id'));
        self::assertSame($secondOriginal->value, DB::table('commercial_ledger_journals')
            ->where('id', $secondReversal->value)->value('linked_journal_id'));
        self::assertSame(2, DB::table('commercial_ledger_journals')
            ->where('source_event_reference', 'event:refund:shared')->where('journal_kind', 'reversal')->count());
    }

    /** @return array{CanonicalIdentifier,CommercialLedgerStore} */
    private function fixtures(): array
    {
        $actor = CanonicalIdentifier::generate();
        $this->postingContracts = new AcceptingCommercialLedgerPostingContractVerifier;
        $this->periodGovernance = new AcceptingCommercialLedgerPeriodGovernanceEvidenceVerifier;
        $store = new CommercialLedgerStore($this, $this->postingContracts, $this->periodGovernance);
        $store->registerAccount('commercial-account:ledger-1', 'account:receivable', 'INR', $actor,
            'register receivable ledger account');
        $store->registerAccount('commercial-account:ledger-1', 'account:revenue', 'INR', $actor,
            'register revenue ledger account');
        $store->openPeriod('commercial-account:ledger-1', 'period:2028',
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'), new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
            $actor, 'open reviewed commercial period');

        return [$actor, $store];
    }

    private function definition(): CommercialLedgerPostingDefinition
    {
        return new CommercialLedgerPostingDefinition('commercial-account:ledger-1', 'period:2028',
            'INR', 'event:invoice-1', 'key:invoice-1',
            new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-01-01T00:00:00Z'), [
                ['line_reference' => 'line:debit', 'account_reference' => 'account:receivable',
                    'side' => 'debit', 'amount_minor' => 1000],
                ['line_reference' => 'line:credit', 'account_reference' => 'account:revenue',
                    'side' => 'credit', 'amount_minor' => 1000],
            ]);
    }
}
