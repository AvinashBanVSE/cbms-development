<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialEventContracts;
use App\Application\Commercial\CommercialInvoiceDefinition;
use App\Application\Commercial\CommercialInvoiceResponsibilityContext;
use App\Application\Commercial\CommercialInvoiceStore;
use App\Application\Commercial\CommercialPaymentAllocationStore;
use App\Application\Commercial\CommercialPaymentAttemptDefinition;
use App\Application\Commercial\CommercialPaymentAttemptState;
use App\Application\Commercial\CommercialPaymentAttemptStore;
use App\Application\Commercial\CommercialPaymentExecutionAdmission;
use App\Application\Commercial\CommercialPaymentExecutionReconciliationWorker;
use App\Application\Commercial\CommercialPaymentExecutionWorker;
use App\Application\Commercial\CommercialPaymentOutcomeBinding;
use App\Application\Commercial\CommercialPaymentOutcomeEvidence;
use App\Application\Commercial\CommercialPaymentOutcomeInquiryAdapter;
use App\Application\Commercial\CommercialPaymentProviderAdapter;
use App\Application\Commercial\CommercialRefundExecutionDefinition;
use App\Application\Commercial\CommercialRefundExecutionOutcomeEvidence;
use App\Application\Commercial\CommercialRefundExecutionState;
use App\Application\Commercial\CommercialRefundExecutionStore;
use App\Application\Commercial\DatabaseCommercialPaymentExecutionAdmission;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialExecutionOutcomeEvidenceVerifier;
use Tests\Support\AcceptingCommercialPaymentOutcomeEvidenceVerifier;
use Tests\Support\CommercialPaymentLedgerPostingTestSupport;
use Tests\TestCase;

final class CommercialPaymentAttemptTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private ?string $deniedOperation = null;

    public function test_payment_attempt_reasons_reject_control_characters_and_malformed_utf8(): void
    {
        $store = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $definition = new CommercialPaymentAttemptDefinition(
            'main-portal:reason', CanonicalIdentifier::generate(), 'method:manual', 1, 'INR', 'payment:reason-validation',
        );
        foreach (["line\nbreak", "line\rbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $store->initiate($definition, CanonicalIdentifier::generate(), $reason);
                self::fail('An invalid payment attempt reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial payment reason is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_attempt_history_identity_rejects_duplicates_and_allows_distinct_revisions(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:history-identity-attempt',
        ), $actor, 'prepare attempt history identity check');

        DB::table('commercial_payment_attempt_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'attempt_id' => $attempt->value,
            'revision' => 2,
            'state' => 'processing',
            'actor_reference' => $actor->value,
            'reason' => 'record distinct attempt history revision',
            'snapshot' => json_encode(['state' => 'processing', 'revision' => 2], JSON_THROW_ON_ERROR),
            'recorded_at' => now(),
        ]);

        self::assertDatabaseHas('commercial_payment_attempt_history', [
            'attempt_id' => $attempt->value,
            'revision' => 2,
        ]);

        try {
            DB::table('commercial_payment_attempt_history')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'attempt_id' => $attempt->value,
                'revision' => 1,
                'state' => 'initiated',
                'actor_reference' => $actor->value,
                'reason' => 'reject duplicate attempt history revision',
                'snapshot' => json_encode(['state' => 'initiated', 'revision' => 1], JSON_THROW_ON_ERROR),
                'recorded_at' => now(),
            ]);
            self::fail('Duplicate revision accepted.');
        } catch (QueryException $exception) {
            self::assertSame('23505', (string) $exception->getCode());
            self::assertStringContainsString('"commercial_payment_history_identity"', $exception->getMessage());
        }
    }

    public function test_payment_history_identity_rejects_duplicates_and_allows_distinct_revisions(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:history-identity-payment',
        ), $actor, 'prepare payment history identity check');
        $attempts->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:history-identity', 1500, 'INR', 'evidence:history-identity',
        ), $actor, 'record payment history identity outcome');
        $payment = DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)->first();
        self::assertNotNull($payment);

        DB::table('commercial_payment_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'payment_id' => $payment->id,
            'revision' => 2,
            'state' => 'reversed_refunded',
            'actor_reference' => $actor->value,
            'reason' => 'record distinct payment history revision',
            'snapshot' => json_encode(['state' => 'reversed_refunded', 'revision' => 2], JSON_THROW_ON_ERROR),
            'recorded_at' => now(),
        ]);

        self::assertDatabaseHas('commercial_payment_history', [
            'payment_id' => $payment->id,
            'revision' => 2,
        ]);

        try {
            DB::table('commercial_payment_history')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'payment_id' => $payment->id,
                'revision' => 1,
                'state' => 'successful',
                'actor_reference' => $actor->value,
                'reason' => 'reject duplicate payment history revision',
                'snapshot' => json_encode(['state' => 'successful', 'revision' => 1], JSON_THROW_ON_ERROR),
                'recorded_at' => now(),
            ]);
            self::fail('Duplicate revision accepted.');
        } catch (QueryException $exception) {
            self::assertSame('23505', (string) $exception->getCode());
            self::assertStringContainsString('"commercial_payment_lifecycle_history_identity"', $exception->getMessage());
        }
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException($operation === 'commercial_payment_attempts.outcome'
                ? 'Commercial payment outcome denied.'
                : 'Commercial payment initiation denied.');
        }
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_one_provider_outcome_cannot_confirm_two_payment_records(): void
    {
        [$actor, $source] = $this->fixtures();
        $store = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $initiate = static fn (string $key) => $store->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $source, 'method:manual', 500, 'INR', $key,
        ), $actor, 'prepare independent instruction');
        $first = $initiate('request:one');
        $second = $initiate('request:two');
        $evidence = new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'external:one', 500, 'INR', 'evidence:one',
        );
        $store->recordOutcome($first, 1, $evidence, $actor, 'confirm first instruction');
        $this->expectExceptionMessage('execution is already recorded');
        $store->recordOutcome($second, 1, $evidence, $actor, 'deny provider replay');
    }

    public function test_keeps_attempt_and_invoice_states_separate_until_authoritative_outcome(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $store = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $definition = new CommercialPaymentAttemptDefinition('main-portal:direct', $invoice, 'method:manual',
            1500, 'INR', 'payment:key-1');
        $attempt = $store->initiate($definition, $actor, 'initiate reviewed payment attempt');
        self::assertSame('initiated', $store->snapshot($attempt)['state']);
        self::assertSame($attempt->value, $store->initiate($definition, $actor, 'replay same payment attempt')->value);
        self::assertSame(2, $store->markProcessing($attempt, 1, $actor, 'begin payment processing'));
        self::assertSame(3, $store->recordOutcome($attempt, 2, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:payment-1', 1500, 'INR', 'evidence:payment-1',
        ), $actor, 'record verified payment outcome'));
        self::assertSame('successful', $store->snapshot($attempt)['state']);
        self::assertSame('open', DB::table('commercial_invoices')->where('id', $invoice->value)->value('state'));
        $payment = DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)->first();
        self::assertNotNull($payment);
        self::assertNotSame($attempt->value, $payment->id);
        self::assertSame($invoice->value, $payment->invoice_id);
        self::assertSame('provider:payment-1', $payment->provider_reference);
        self::assertSame('evidence:payment-1', $payment->evidence_reference);
        self::assertSame('successful', $payment->state);
        self::assertSame(1, $payment->revision);
        self::assertSame(1, DB::table('commercial_payment_history')->where('payment_id', $payment->id)->count());
    }

    public function test_provider_worker_commits_processing_before_recording_verified_success(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 500, 'INR', 'payment:worker-success',
        ), $actor, 'initiate payment for provider worker');
        $admission = new class implements CommercialPaymentExecutionAdmission
        {
            public function assertEligible(CommercialPaymentOutcomeBinding $binding): void
            {
                TestCase::assertSame(CommercialPaymentAttemptState::Initiated, $binding->state);
            }
        };
        $provider = new class implements CommercialPaymentProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialPaymentOutcomeBinding $binding): CommercialPaymentOutcomeEvidence
            {
                $this->calls++;
                TestCase::assertSame(CommercialPaymentAttemptState::Processing, $binding->state);
                TestCase::assertSame(2, $binding->revision);

                return new CommercialPaymentOutcomeEvidence(
                    CommercialPaymentAttemptState::Successful, 'provider:worker-success', 500, 'INR',
                    'evidence:worker-success',
                );
            }
        };

        $revision = (new CommercialPaymentExecutionWorker($attempts, $admission, $provider))->execute(
            $attempt, 1, $actor, 'execute through provider boundary',
        );

        self::assertSame(3, $revision);
        self::assertSame(1, $provider->calls);
        self::assertSame('successful', $attempts->snapshot($attempt)['state']);
        self::assertDatabaseHas('commercial_payments', ['payment_attempt_id' => $attempt->value,
            'provider_reference' => 'provider:worker-success']);
    }

    public function test_provider_worker_keeps_transport_unknown_processing_and_does_not_retry(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 500, 'INR', 'payment:worker-unknown',
        ), $actor, 'initiate uncertain provider worker payment');
        $admission = new class implements CommercialPaymentExecutionAdmission
        {
            public function assertEligible(CommercialPaymentOutcomeBinding $binding): void
            {
                TestCase::assertSame(CommercialPaymentAttemptState::Initiated, $binding->state);
            }
        };
        $provider = new class implements CommercialPaymentProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $worker = new CommercialPaymentExecutionWorker($attempts, $admission, $provider);

        self::assertNull($worker->execute($attempt, 1, $actor, 'record uncertain provider execution'));
        self::assertSame('processing', $attempts->snapshot($attempt)['state']);
        self::assertSame(1, $provider->calls);
        $this->expectExceptionMessage('Commercial payment provider binding is unavailable.');
        $worker->execute($attempt, 2, $actor, 'do not retry uncertain provider execution');
    }

    public function test_reconciliation_inquires_exact_processing_payment_without_resubmitting(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 500, 'INR', 'payment:reconcile-unknown',
        ), $actor, 'initiate payment for outcome reconciliation');
        $admission = new class implements CommercialPaymentExecutionAdmission
        {
            public function assertEligible(CommercialPaymentOutcomeBinding $binding): void
            {
                TestCase::assertSame(CommercialPaymentAttemptState::Initiated, $binding->state);
            }
        };
        $submitter = new class implements CommercialPaymentProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        self::assertNull((new CommercialPaymentExecutionWorker($attempts, $admission, $submitter))
            ->execute($attempt, 1, $actor, 'persist uncertain payment execution'));
        $provider = new class implements CommercialPaymentOutcomeInquiryAdapter
        {
            public ?CommercialPaymentOutcomeBinding $inquired = null;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                $this->inquired = $binding;

                return new CommercialPaymentOutcomeEvidence(CommercialPaymentAttemptState::Successful,
                    'provider:payment-reconcile', 500, 'INR', 'evidence:payment-reconcile');
            }
        };

        self::assertSame(3, (new CommercialPaymentExecutionReconciliationWorker($attempts, $provider))
            ->reconcile($attempt, 2, $actor, 'reconcile uncertain payment outcome'));
        self::assertSame(1, $submitter->calls);
        self::assertNotNull($provider->inquired);
        self::assertSame($attempt->value, $provider->inquired->attemptReference);
        self::assertSame(CommercialPaymentAttemptState::Processing, $provider->inquired->state);
        self::assertSame(CommercialPaymentAttemptState::Successful->value, $attempts->snapshot($attempt)['state']);
    }

    public function test_reconciliation_transport_failure_keeps_payment_processing(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 400, 'INR', 'payment:reconcile-transport-failure',
        ), $actor, 'prepare payment status inquiry failure');
        $attempts->markProcessing($attempt, 1, $actor, 'persist Processing before status inquiry');
        $provider = new class implements CommercialPaymentOutcomeInquiryAdapter
        {
            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                throw new \RuntimeException('Synthetic inquiry transport failure.');
            }
        };

        self::assertNull((new CommercialPaymentExecutionReconciliationWorker($attempts, $provider))
            ->reconcile($attempt, 2, $actor, 'retain unresolved payment after inquiry failure'));
        self::assertSame(CommercialPaymentAttemptState::Processing->value, $attempts->snapshot($attempt)['state']);
    }

    public function test_reconciliation_requires_current_authority_before_provider_inquiry(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 200, 'INR', 'payment:reconcile-unauthorized',
        ), $actor, 'prepare unauthorized payment inquiry');
        $attempts->markProcessing($attempt, 1, $actor, 'persist payment Processing before unauthorized inquiry');
        $provider = new class implements CommercialPaymentOutcomeInquiryAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $this->deniedOperation = 'commercial_payment_attempts.outcome';

        try {
            (new CommercialPaymentExecutionReconciliationWorker($attempts, $provider))
                ->reconcile($attempt, 2, $actor, 'deny unauthorized payment inquiry');
            self::fail('Unauthorized actor reached the payment provider inquiry.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment outcome denied.', $exception->getMessage());
        }
        self::assertSame(0, $provider->calls);
        self::assertSame(CommercialPaymentAttemptState::Processing->value, $attempts->snapshot($attempt)['state']);
    }

    public function test_reconciliation_rejects_a_different_provider_method_before_inquiry(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 200, 'INR', 'payment:reconcile-method-mismatch',
        ), $actor, 'prepare payment inquiry method mismatch');
        $attempts->markProcessing($attempt, 1, $actor, 'persist payment Processing before method mismatch');
        $provider = new class implements CommercialPaymentOutcomeInquiryAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:other';
            }

            public function inquire(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };

        try {
            (new CommercialPaymentExecutionReconciliationWorker($attempts, $provider))
                ->reconcile($attempt, 2, $actor, 'reject mismatched payment inquiry method');
            self::fail('A different payment method reached provider inquiry.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment reconciliation binding is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, $provider->calls);
        self::assertSame(CommercialPaymentAttemptState::Processing->value, $attempts->snapshot($attempt)['state']);
    }

    public function test_database_admission_holds_in_flight_collection_before_dispatching_another_attempt(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $first = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 800, 'INR', 'payment:worker-hold-first',
        ), $actor, 'initiate first held collection');
        $second = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 800, 'INR', 'payment:worker-hold-second',
        ), $actor, 'initiate second held collection');
        $unknownProvider = new class implements CommercialPaymentProviderAdapter
        {
            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                return null;
            }
        };
        $worker = new CommercialPaymentExecutionWorker($attempts,
            new DatabaseCommercialPaymentExecutionAdmission, $unknownProvider);
        self::assertNull($worker->execute($first, 1, $actor, 'retain uncertain first collection'));

        $provider = new class implements CommercialPaymentProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $secondWorker = new CommercialPaymentExecutionWorker($attempts,
            new DatabaseCommercialPaymentExecutionAdmission, $provider);
        try {
            $secondWorker->execute($second, 1, $actor, 'deny over-reserving collection');
            self::fail('A second provider execution exceeded the available invoice balance.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment amount exceeds the currently available invoice balance.',
                $exception->getMessage());
        }

        self::assertSame(0, $provider->calls);
        self::assertSame('initiated', $attempts->snapshot($second)['state']);
    }

    public function test_database_admission_reduces_unallocated_payment_hold_after_partial_refund(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempts = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $existing = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1000, 'INR', 'payment:worker-partial-refund-source',
        ), $actor, 'initiate unallocated refundable Payment');
        $attempts->recordOutcome($existing, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:worker-partial-refund-source', 1000, 'INR',
            'evidence:worker-partial-refund-source',
        ), $actor, 'confirm unallocated refundable Payment');
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $existing, 400, 'INR', 'refund:worker-partial-refund-source',
        ), $actor, 'initiate partial refund before another collection');
        $refunds->recordOutcome($refund, 1, new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:worker-partial-refund-source-outcome', 400, 'INR',
            'evidence:worker-partial-refund-source-outcome',
        ), $actor, 'confirm partial refund before another collection');
        $next = $attempts->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 700, 'INR', 'payment:worker-after-partial-refund',
        ), $actor, 'initiate collection against remaining balance');
        $provider = new class implements CommercialPaymentProviderAdapter
        {
            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence
            {
                return null;
            }
        };
        $worker = new CommercialPaymentExecutionWorker($attempts,
            new DatabaseCommercialPaymentExecutionAdmission, $provider);

        self::assertNull($worker->execute($next, 1, $actor,
            'process collection after partial refund released unallocated funds'));
        self::assertSame('processing', $attempts->snapshot($next)['state']);
    }

    public function test_exact_terminal_outcome_replay_returns_the_committed_revision_and_rechecks_authority(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $store = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $store->initiate(new CommercialPaymentAttemptDefinition('main-portal:direct', $invoice,
            'method:manual', 1500, 'INR', 'payment:key-outcome-replay'), $actor,
            'prepare payment callback replay');
        $evidence = new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:replayed-payment', 1500, 'INR',
            'evidence:replayed-payment',
        );

        self::assertSame(2, $store->recordOutcome($attempt, 1, $evidence, $actor, 'record payment callback'));
        $payment = DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)->first();
        self::assertNotNull($payment);
        $outbox = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_SUCCESSFUL)
            ->whereRaw("payload->>'attempt_id' = ?", [$attempt->value])->first();
        self::assertNotNull($outbox);
        self::assertSame([
            'payment_id' => $payment->id,
            'attempt_id' => $attempt->value,
            'invoice_id' => $payment->invoice_id,
        ], json_decode($outbox->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(2, $store->recordOutcome($attempt, 1, $evidence, $actor, 'replay payment callback'));
        self::assertSame(1, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_SUCCESSFUL)
            ->whereRaw("payload->>'attempt_id' = ?", [$attempt->value])->count());
        self::assertSame(2, DB::table('commercial_payment_attempt_history')->where('attempt_id', $attempt->value)->count());
        self::assertSame(1, DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)->count());

        $this->deniedOperation = 'commercial_payment_attempts.outcome';
        try {
            $store->recordOutcome($attempt, 1, $evidence, $actor, 'deny payment callback replay');
            self::fail('An unauthorized exact outcome replay returned the committed revision.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment outcome denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;

        try {
            $store->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
                CommercialPaymentAttemptState::Successful, 'provider:replayed-payment', 1500, 'INR',
                'evidence:substituted-payment',
            ), $actor, 'reject substituted payment evidence');
            self::fail('A different evidence reference replayed a committed payment outcome.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment outcome is unavailable.', $exception->getMessage());
        }

        self::assertSame(2, DB::table('commercial_payment_attempt_history')->where('attempt_id', $attempt->value)->count());
        self::assertSame('successful', $store->snapshot($attempt)['state']);
        DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_SUCCESSFUL)
            ->whereRaw("payload->>'attempt_id' = ?", [$attempt->value])->delete();
        try {
            $store->recordOutcome($attempt, 1, $evidence, $actor, 'reject replay with missing payment event');
            self::fail('A successful payment replay concealed its missing durable event.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Successful commercial payment event is unavailable.', $exception->getMessage());
        }
    }

    public function test_rejects_mismatched_outcome_evidence_and_conflicting_idempotency(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $store = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $definition = new CommercialPaymentAttemptDefinition('main-portal:direct', $invoice, 'method:manual',
            1500, 'INR', 'payment:key-2');
        $attempt = $store->initiate($definition, $actor, 'initiate second payment attempt');
        try {
            $store->initiate(new CommercialPaymentAttemptDefinition('main-portal:direct', $invoice, 'method:manual',
                1000, 'INR', 'payment:key-2'), $actor, 'reject conflicting retry');
            self::fail('A conflicting payment idempotency key was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment idempotency key conflicts.', $exception->getMessage());
        }
        $this->expectExceptionMessage('outcome is unavailable');
        $store->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:payment-2', 1000, 'INR', 'evidence:payment-2',
        ), $actor, 'reject mismatched payment evidence');
    }

    public function test_default_fail_closed_verifier_keeps_an_unverified_outcome_unresolved(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempt = (new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier))
            ->initiate(new CommercialPaymentAttemptDefinition('main-portal:direct', $invoice, 'method:manual',
                1500, 'INR', 'payment:key-unverified'), $actor, 'prepare unverified payment outcome');
        $store = new CommercialPaymentAttemptStore($this);

        try {
            $store->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
                CommercialPaymentAttemptState::Successful, 'provider:unverified', 1500, 'INR', 'evidence:unverified',
            ), $actor, 'reject unauthenticated outcome');
            self::fail('An outcome without an authoritative verifier was recorded.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment evidence verification is unavailable.', $exception->getMessage());
        }

        self::assertSame('initiated', $store->snapshot($attempt)['state']);
        self::assertSame(1, DB::table('commercial_payment_attempt_history')->where('attempt_id', $attempt->value)->count());
    }

    public function test_failed_attempt_does_not_create_a_payment_record(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $store = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $store->initiate(new CommercialPaymentAttemptDefinition('main-portal:direct', $invoice,
            'method:manual', 1500, 'INR', 'payment:key-failed-no-record'), $actor,
            'prepare payment attempt that will fail');

        $store->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Failed, 'provider:declined', 1500, 'INR', 'evidence:declined',
        ), $actor, 'record authoritative failed outcome');

        self::assertSame('failed', $store->snapshot($attempt)['state']);
        self::assertFalse(DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)->exists());
        self::assertSame(0, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_SUCCESSFUL)->count());
    }

    public function test_idempotent_initiation_replay_returns_the_existing_attempt_after_invoice_is_paid(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $store = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $definition = new CommercialPaymentAttemptDefinition('main-portal:direct', $invoice, 'method:manual',
            1500, 'INR', 'payment:key-paid-replay');
        $attempt = $store->initiate($definition, $actor, 'initiate payment before settlement');
        $store->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:paid-replay', 1500, 'INR', 'evidence:paid-replay',
        ), $actor, 'record verified payment outcome');
        $allocation = (new CommercialPaymentAllocationStore($this))->allocate($attempt, $invoice, 1500, $actor,
            'allocate payment and close invoice');
        self::assertSame(DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)->value('id'),
            DB::table('commercial_payment_allocations')->where('id', $allocation->value)->value('payment_id'));
        self::assertSame('paid', DB::table('commercial_invoices')->where('id', $invoice->value)->value('state'));

        $this->deniedOperation = 'commercial_payment_attempts.initiate';
        try {
            $store->initiate($definition, $actor, 'deny payment initiation replay');
            self::fail('An unauthorized payment initiation replay returned the existing attempt.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment initiation denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame($attempt->value, $store->initiate($definition, $actor,
            'replay original payment initiation')->value);
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier} */
    private function fixtures(): array
    {
        $actor = CanonicalIdentifier::generate();
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:payment-1', 'main-portal:direct',
        ), $actor, 'register payment commercial account');
        $invoice = (new CommercialInvoiceStore($this))->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', 'commercial-account:payment-1', 'INR',
            new DateTimeImmutable('2099-01-01T00:00:00+00:00'), [[
                'line_reference' => 'line:one', 'source_reference' => 'order:one',
                'product_reference' => 'customer.base', 'product_version' => 1,
                'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 1500,
            ]], new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture',
                'billing:fixture', 'tax:fixture'),
        ), $actor, 'create payment invoice');
        (new CommercialInvoiceStore($this))->issue($invoice, 1, $actor, 'issue payment invoice');
        CommercialPaymentLedgerPostingTestSupport::configure($this, $actor, 'commercial-account:payment-1');

        return [$actor, $invoice];
    }
}
