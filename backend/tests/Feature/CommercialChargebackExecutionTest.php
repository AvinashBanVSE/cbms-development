<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialChargebackExecutionDefinition;
use App\Application\Commercial\CommercialChargebackExecutionOutcomeEvidence;
use App\Application\Commercial\CommercialChargebackExecutionReconciliationWorker;
use App\Application\Commercial\CommercialChargebackExecutionState;
use App\Application\Commercial\CommercialChargebackExecutionStore;
use App\Application\Commercial\CommercialChargebackExecutionWorker;
use App\Application\Commercial\CommercialChargebackOutcomeInquiryAdapter;
use App\Application\Commercial\CommercialChargebackProviderAdapter;
use App\Application\Commercial\CommercialEventContracts;
use App\Application\Commercial\CommercialExecutionOutcomeBinding;
use App\Application\Commercial\CommercialInvoiceDefinition;
use App\Application\Commercial\CommercialInvoiceResponsibilityContext;
use App\Application\Commercial\CommercialInvoiceStore;
use App\Application\Commercial\CommercialPaymentAttemptDefinition;
use App\Application\Commercial\CommercialPaymentAttemptState;
use App\Application\Commercial\CommercialPaymentAttemptStore;
use App\Application\Commercial\CommercialPaymentOutcomeEvidence;
use App\Application\Commercial\CommercialRefundExecutionDefinition;
use App\Application\Commercial\CommercialRefundExecutionOutcomeEvidence;
use App\Application\Commercial\CommercialRefundExecutionState;
use App\Application\Commercial\CommercialRefundExecutionStore;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialExecutionOutcomeEvidenceVerifier;
use Tests\Support\AcceptingCommercialPaymentOutcomeEvidenceVerifier;
use Tests\TestCase;

final class CommercialChargebackExecutionTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function test_chargeback_reasons_reject_control_characters_and_malformed_utf8(): void
    {
        $store = new CommercialChargebackExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $actor = CanonicalIdentifier::generate();
        $definition = new CommercialChargebackExecutionDefinition(
            'main-portal:reason', CanonicalIdentifier::generate(), 1, 'INR', 'chargeback:reason-validation',
        );
        foreach (["line\nbreak", "line\rbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $store->initiate($definition, $actor, $reason);
                self::fail('An invalid chargeback reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial chargeback reason is unavailable.', $exception->getMessage());
            }
        }
    }

    private ?string $deniedOperation = null;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial chargeback initiation denied.');
        }
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_one_provider_outcome_cannot_confirm_two_chargeback_records(): void
    {
        [$actor, $source] = $this->fixtures();
        $store = new CommercialChargebackExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $initiate = static fn (string $key) => $store->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $source, 500, 'INR', $key,
        ), $actor, 'prepare independent instruction');
        $first = $initiate('request:one');
        $second = $initiate('request:two');
        $evidence = new CommercialChargebackExecutionOutcomeEvidence(
            CommercialChargebackExecutionState::Successful, 'external:one', 500, 'INR', 'evidence:one',
        );
        $store->recordOutcome($first, 1, $evidence, $actor, 'confirm first instruction');
        $this->expectExceptionMessage('execution is already recorded');
        $store->recordOutcome($second, 1, $evidence, $actor, 'deny provider replay');
    }

    public function test_records_a_distinct_chargeback_lifecycle_without_rewriting_the_payment(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 500, 'INR', 'chargeback:one',
        ), $actor, 'record chargeback event');
        $chargebacks->process($chargeback, 1, $actor, 'process chargeback event');
        $chargebacks->recordOutcome($chargeback, 2, new CommercialChargebackExecutionOutcomeEvidence(
            CommercialChargebackExecutionState::Successful, 'provider:chargeback-one', 500, 'INR',
            'evidence:chargeback-one',
        ), $actor, 'record confirmed chargeback');

        self::assertSame(CommercialChargebackExecutionState::Successful->value,
            $chargebacks->snapshot($chargeback)['state']);
        self::assertSame(CommercialPaymentAttemptState::Successful->value,
            DB::table('commercial_payment_attempts')->where('id', $payment->value)->value('state'));
        self::assertSame(3, DB::table('commercial_chargeback_execution_history')
            ->where('chargeback_execution_id', $chargeback->value)->count());
    }

    public function test_full_confirmed_chargeback_reverses_the_payment_with_its_linked_evidence(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this,
            new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 1500, 'INR', 'chargeback:full-reversal',
        ), $actor, 'reserve full confirmed chargeback');
        $evidence = new CommercialChargebackExecutionOutcomeEvidence(
            CommercialChargebackExecutionState::Successful, 'provider:full-chargeback', 1500, 'INR',
            'evidence:full-chargeback',
        );
        self::assertSame(2, $chargebacks->recordOutcome($chargeback, 1, $evidence, $actor,
            'confirm full chargeback'));
        self::assertSame(2, $chargebacks->recordOutcome($chargeback, 1, $evidence, $actor,
            'replay confirmed full chargeback'));

        $paymentRecord = DB::table('commercial_payments')->where('payment_attempt_id', $payment->value)->first();
        self::assertNotNull($paymentRecord);
        $outbox = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::CHARGEBACK_SUCCESSFUL)
            ->whereRaw("payload->>'chargeback_execution_id' = ?", [$chargeback->value])->first();
        self::assertNotNull($outbox);
        self::assertSame([
            'chargeback_execution_id' => $chargeback->value,
            'payment_id' => $paymentRecord->id,
        ], json_decode($outbox->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(1, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::CHARGEBACK_SUCCESSFUL)
            ->whereRaw("payload->>'chargeback_execution_id' = ?", [$chargeback->value])->count());
        $reversal = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$chargeback->value])->first();
        self::assertNotNull($reversal);
        self::assertSame([
            'payment_id' => $paymentRecord->id,
            'execution_id' => $chargeback->value,
            'execution_kind' => 'chargeback',
        ], json_decode($reversal->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(1, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$chargeback->value])->count());

        self::assertSame(CommercialPaymentAttemptState::ReversedRefunded->value,
            DB::table('commercial_payment_attempts')->where('id', $payment->value)->value('state'));
        $paymentRecord = DB::table('commercial_payments')->where('payment_attempt_id', $payment->value)->first();
        self::assertNotNull($paymentRecord);
        self::assertSame(CommercialPaymentAttemptState::ReversedRefunded->value, $paymentRecord->state);
        self::assertSame(2, DB::table('commercial_payment_history')->where('payment_id', $paymentRecord->id)->count());
        self::assertSame(2, DB::table('commercial_chargeback_execution_history')
            ->where('chargeback_execution_id', $chargeback->value)->count());
        $history = DB::table('commercial_payment_attempt_history')->where('attempt_id', $payment->value)
            ->where('state', CommercialPaymentAttemptState::ReversedRefunded->value)->first();
        self::assertNotNull($history);
        self::assertIsString($history->snapshot);
        $snapshot = json_decode($history->snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);
        self::assertSame(1500, $snapshot['confirmed_reversal_minor'] ?? null);
        $reversals = $snapshot['confirmed_reversals'] ?? null;
        self::assertIsArray($reversals);
        self::assertSame([['type' => 'chargeback', 'reference' => $chargeback->value, 'amount_minor' => 1500]],
            $reversals);
        DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::CHARGEBACK_SUCCESSFUL)
            ->whereRaw("payload->>'chargeback_execution_id' = ?", [$chargeback->value])->delete();
        try {
            $chargebacks->recordOutcome($chargeback, 1, $evidence, $actor,
                'reject chargeback replay with missing outcome event');
            self::fail('A successful chargeback replay concealed its missing outcome event.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Successful commercial chargeback event is unavailable.', $exception->getMessage());
        }
    }

    public function test_confirmed_chargeback_and_refund_combine_before_full_payment_reversal(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this,
            new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 500, 'INR', 'chargeback:combined-reversal',
        ), $actor, 'reserve partial confirmed chargeback');
        $chargebacks->recordOutcome($chargeback, 1, new CommercialChargebackExecutionOutcomeEvidence(
            CommercialChargebackExecutionState::Successful, 'provider:combined-chargeback', 500, 'INR',
            'evidence:combined-chargeback',
        ), $actor, 'confirm partial chargeback');
        self::assertSame(CommercialPaymentAttemptState::Successful->value,
            DB::table('commercial_payment_attempts')->where('id', $payment->value)->value('state'));

        $refunds = new CommercialRefundExecutionStore($this,
            new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 1000, 'INR', 'refund:combined-reversal',
        ), $actor, 'reserve remaining refund balance');
        $refunds->recordOutcome($refund, 1, new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:combined-refund', 1000, 'INR',
            'evidence:combined-refund',
        ), $actor, 'confirm remaining refund');

        self::assertSame(CommercialPaymentAttemptState::ReversedRefunded->value,
            DB::table('commercial_payment_attempts')->where('id', $payment->value)->value('state'));
        $history = DB::table('commercial_payment_attempt_history')->where('attempt_id', $payment->value)
            ->where('state', CommercialPaymentAttemptState::ReversedRefunded->value)->first();
        self::assertNotNull($history);
        self::assertIsString($history->snapshot);
        $snapshot = json_decode($history->snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);
        self::assertSame(1500, $snapshot['confirmed_reversal_minor'] ?? null);
        $reversals = $snapshot['confirmed_reversals'] ?? null;
        self::assertIsArray($reversals);
        self::assertSame(['chargeback', 'refund'], array_column($reversals, 'type'));
        self::assertSame([$chargeback->value, $refund->value],
            array_column($reversals, 'reference'));
    }

    public function test_default_fail_closed_verifier_keeps_an_unverified_chargeback_unresolved(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this);
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 500, 'INR', 'chargeback:unverified-outcome',
        ), $actor, 'prepare unverified chargeback outcome');

        try {
            $chargebacks->recordOutcome($chargeback, 1, new CommercialChargebackExecutionOutcomeEvidence(
                CommercialChargebackExecutionState::Successful, 'provider:unverified-chargeback', 500, 'INR',
                'evidence:unverified-chargeback',
            ), $actor, 'reject unauthenticated chargeback outcome');
            self::fail('An unverified chargeback outcome was recorded.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial execution evidence verification is unavailable.', $exception->getMessage());
        }

        self::assertSame(CommercialChargebackExecutionState::Pending->value,
            $chargebacks->snapshot($chargeback)['state']);
        self::assertSame(1, DB::table('commercial_chargeback_execution_history')
            ->where('chargeback_execution_id', $chargeback->value)->count());
    }

    public function test_provider_worker_records_exact_chargeback_and_preserves_uncertain_result_for_reconciliation(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this,
            new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 500, 'INR', 'chargeback:worker-success',
        ), $actor, 'prepare chargeback worker success');
        $provider = new class implements CommercialChargebackProviderAdapter
        {
            public ?CommercialExecutionOutcomeBinding $submitted = null;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): CommercialChargebackExecutionOutcomeEvidence
            {
                $this->submitted = $binding;

                return new CommercialChargebackExecutionOutcomeEvidence(CommercialChargebackExecutionState::Successful,
                    'provider:chargeback-worker-success', 500, 'INR', 'evidence:chargeback-worker-success');
            }
        };
        $worker = new CommercialChargebackExecutionWorker($chargebacks, $provider);

        self::assertSame(3, $worker->execute($chargeback, 1, $actor, 'execute exact chargeback worker binding'));
        self::assertNotNull($provider->submitted);
        self::assertSame(CommercialChargebackExecutionState::Processing->value, $provider->submitted->state);
        self::assertSame($chargeback->value, $provider->submitted->executionReference);
        self::assertSame(CommercialChargebackExecutionState::Successful->value,
            $chargebacks->snapshot($chargeback)['state']);

        $unknown = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 300, 'INR', 'chargeback:worker-unknown',
        ), $actor, 'prepare uncertain chargeback worker');
        $uncertainProvider = new class implements CommercialChargebackProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialChargebackExecutionOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $uncertainWorker = new CommercialChargebackExecutionWorker($chargebacks, $uncertainProvider);

        self::assertNull($uncertainWorker->execute($unknown, 1, $actor, 'retain uncertain chargeback result'));
        self::assertSame(CommercialChargebackExecutionState::Processing->value,
            $chargebacks->snapshot($unknown)['state']);
        self::assertSame(1, $uncertainProvider->calls);

        $transport = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 200, 'INR', 'chargeback:worker-transport',
        ), $actor, 'prepare failed transport chargeback worker');
        $failingProvider = new class implements CommercialChargebackProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialChargebackExecutionOutcomeEvidence
            {
                $this->calls++;
                throw new \RuntimeException('Provider transport failed after dispatch.');
            }
        };
        $failingWorker = new CommercialChargebackExecutionWorker($chargebacks, $failingProvider);

        self::assertNull($failingWorker->execute($transport, 1, $actor, 'retain transport-unknown chargeback'));
        self::assertSame(CommercialChargebackExecutionState::Processing->value,
            $chargebacks->snapshot($transport)['state']);
        self::assertSame(1, $failingProvider->calls);
    }

    public function test_reconciliation_inquires_exact_processing_chargeback_and_records_verified_outcome(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this,
            new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 300, 'INR', 'chargeback:reconcile',
        ), $actor, 'prepare chargeback reconciliation');
        self::assertSame(2, $chargebacks->process($chargeback, 1, $actor, 'persist Processing before lost response'));
        $provider = new class implements CommercialChargebackOutcomeInquiryAdapter
        {
            public ?CommercialExecutionOutcomeBinding $inquired = null;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialChargebackExecutionOutcomeEvidence
            {
                $this->inquired = $binding;

                return new CommercialChargebackExecutionOutcomeEvidence(CommercialChargebackExecutionState::Successful,
                    'provider:chargeback-reconcile', 300, 'INR', 'evidence:chargeback-reconcile');
            }
        };

        self::assertSame(3, (new CommercialChargebackExecutionReconciliationWorker($chargebacks, $provider))
            ->reconcile($chargeback, 2, $actor, 'reconcile uncertain chargeback outcome'));
        self::assertNotNull($provider->inquired);
        self::assertSame($chargeback->value, $provider->inquired->executionReference);
        self::assertSame(CommercialChargebackExecutionState::Processing->value, $provider->inquired->state);
        self::assertSame(CommercialChargebackExecutionState::Successful->value,
            $chargebacks->snapshot($chargeback)['state']);
    }

    public function test_reconciliation_transport_failure_keeps_chargeback_processing(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this,
            new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 200, 'INR', 'chargeback:reconcile-transport-failure',
        ), $actor, 'prepare chargeback status inquiry failure');
        $chargebacks->process($chargeback, 1, $actor, 'persist Processing before status inquiry');
        $provider = new class implements CommercialChargebackOutcomeInquiryAdapter
        {
            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialChargebackExecutionOutcomeEvidence
            {
                throw new \RuntimeException('Synthetic inquiry transport failure.');
            }
        };

        self::assertNull((new CommercialChargebackExecutionReconciliationWorker($chargebacks, $provider))
            ->reconcile($chargeback, 2, $actor, 'retain unresolved chargeback after inquiry failure'));
        self::assertSame(CommercialChargebackExecutionState::Processing->value,
            $chargebacks->snapshot($chargeback)['state']);
    }

    public function test_reconciliation_requires_current_authority_before_provider_inquiry(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this,
            new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 200, 'INR', 'chargeback:reconcile-unauthorized',
        ), $actor, 'prepare unauthorized chargeback inquiry');
        $chargebacks->process($chargeback, 1, $actor, 'persist chargeback Processing before unauthorized inquiry');
        $provider = new class implements CommercialChargebackOutcomeInquiryAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialChargebackExecutionOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $this->deniedOperation = 'commercial_chargeback_executions.outcome';

        try {
            (new CommercialChargebackExecutionReconciliationWorker($chargebacks, $provider))
                ->reconcile($chargeback, 2, $actor, 'deny unauthorized chargeback inquiry');
            self::fail('Unauthorized actor reached the chargeback provider inquiry.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial chargeback initiation denied.', $exception->getMessage());
        }
        self::assertSame(0, $provider->calls);
        self::assertSame(CommercialChargebackExecutionState::Processing->value,
            $chargebacks->snapshot($chargeback)['state']);
    }

    public function test_chargeback_reservation_counts_existing_refunds_and_replays_safely(): void
    {
        [$actor, $payment] = $this->fixtures();
        (new CommercialRefundExecutionStore($this))->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 1200, 'INR', 'refund:reserved-before-chargeback',
        ), $actor, 'reserve refund before chargeback');
        $chargebacks = new CommercialChargebackExecutionStore($this);

        try {
            $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
                'main-portal:direct', $payment, 301, 'INR', 'chargeback:over-reserved',
            ), $actor, 'reject chargeback over shared payment balance');
            self::fail('A chargeback over the shared payment balance was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial chargeback amount exceeds the available balance.', $exception->getMessage());
        }

        $definition = new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 300, 'INR', 'chargeback:replay',
        );
        $first = $chargebacks->initiate($definition, $actor, 'reserve chargeback balance');
        self::assertSame($first->value, $chargebacks->initiate($definition, $actor, 'replay chargeback balance')->value);
    }

    public function test_idempotent_chargeback_replay_survives_a_later_full_payment_reversal(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this);
        $chargebackDefinition = new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 500, 'INR', 'chargeback:replay-after-refund',
        );
        $chargeback = $chargebacks->initiate($chargebackDefinition, $actor, 'initiate chargeback');
        $chargebacks->cancel($chargeback, 1, $actor, 'cancel chargeback before execution');

        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 1500, 'INR', 'refund:remaining-after-chargeback',
        ), $actor, 'initiate remaining refund');
        $refunds->recordOutcome($refund, 1, new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:refund-after-chargeback', 1500, 'INR',
            'evidence:refund-after-chargeback',
        ), $actor, 'confirm remaining refund');

        self::assertSame(CommercialPaymentAttemptState::ReversedRefunded->value,
            DB::table('commercial_payment_attempts')->where('id', $payment->value)->value('state'));
        $this->deniedOperation = 'commercial_chargeback_executions.initiate';
        try {
            $chargebacks->initiate($chargebackDefinition, $actor, 'deny reversed-payment chargeback replay');
            self::fail('An unauthorized chargeback initiation replay returned the existing execution.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial chargeback initiation denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame($chargeback->value, $chargebacks->initiate($chargebackDefinition, $actor,
            'replay completed chargeback')->value);
    }

    public function test_refund_respects_chargeback_hold_and_releases_only_after_cancellation(): void
    {
        [$actor, $payment] = $this->fixtures();
        $chargebacks = new CommercialChargebackExecutionStore($this);
        $id = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', $payment, 1200, 'INR', 'chargeback:reserved',
        ), $actor, 'reserve disputed balance');
        $refunds = new CommercialRefundExecutionStore($this);
        $request = new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 301, 'INR', 'refund:excess',
        );
        try {
            $refunds->initiate($request, $actor, 'deny shared balance overdraft');
            self::fail('Refund ignored the chargeback.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('exceeds the refundable balance', $error->getMessage());
        }
        self::assertSame(0, DB::table('commercial_refund_executions')->where('payment_attempt_id', $payment->value)->count());
        $chargebacks->cancel($id, 1, $actor, 'release pending reservation');
        $refund = $refunds->initiate($request, $actor, 'refund after release');
        self::assertSame($refund->value, $refunds->initiate($request, $actor, 'retry refund')->value);
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier} */
    private function fixtures(): array
    {
        $actor = CanonicalIdentifier::generate();
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:chargeback-1', 'main-portal:direct',
        ), $actor, 'register chargeback account');
        $invoice = (new CommercialInvoiceStore($this))->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', 'commercial-account:chargeback-1', 'INR',
            new DateTimeImmutable('2099-01-01T00:00:00+00:00'), [[
                'line_reference' => 'line:one', 'source_reference' => 'order:chargeback',
                'product_reference' => 'customer.base', 'product_version' => 1,
                'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 1500,
            ]], new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture',
                'billing:fixture', 'tax:fixture'),
        ), $actor, 'create chargeback invoice');
        (new CommercialInvoiceStore($this))->issue($invoice, 1, $actor, 'issue chargeback invoice');
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $payment = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:chargeback-1',
        ), $actor, 'initiate chargeback payment');
        $payments->recordOutcome($payment, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:chargeback-payment', 1500, 'INR',
            'evidence:chargeback-payment',
        ), $actor, 'confirm chargeback payment');

        return [$actor, $payment];
    }
}
