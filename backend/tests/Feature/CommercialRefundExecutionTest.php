<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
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
use App\Application\Commercial\CommercialRefundExecutionReconciliationWorker;
use App\Application\Commercial\CommercialRefundExecutionState;
use App\Application\Commercial\CommercialRefundExecutionStore;
use App\Application\Commercial\CommercialRefundExecutionWorker;
use App\Application\Commercial\CommercialRefundOutcomeInquiryAdapter;
use App\Application\Commercial\CommercialRefundProviderAdapter;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialExecutionOutcomeEvidenceVerifier;
use Tests\Support\AcceptingCommercialPaymentOutcomeEvidenceVerifier;
use Tests\TestCase;

final class CommercialRefundExecutionTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function test_refund_reasons_reject_control_characters_and_malformed_utf8(): void
    {
        $store = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $actor = CanonicalIdentifier::generate();
        $definition = new CommercialRefundExecutionDefinition(
            'main-portal:reason', CanonicalIdentifier::generate(), 1, 'INR', 'refund:reason-validation',
        );
        foreach (["line\nbreak", "line\rbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $store->initiate($definition, $actor, $reason);
                self::fail('An invalid refund reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial refund reason is unavailable.', $exception->getMessage());
            }
        }
    }

    private ?string $deniedOperation = null;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial refund initiation denied.');
        }
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_one_provider_outcome_cannot_confirm_two_refund_records(): void
    {
        [$actor, $source] = $this->fixtures();
        $store = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $initiate = static fn (string $key) => $store->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $source, 500, 'INR', $key,
        ), $actor, 'prepare independent instruction');
        $first = $initiate('request:one');
        $second = $initiate('request:two');
        $evidence = new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'external:one', 500, 'INR', 'evidence:one',
        );
        $store->recordOutcome($first, 1, $evidence, $actor, 'confirm first instruction');
        $this->expectExceptionMessage('execution is already recorded');
        $store->recordOutcome($second, 1, $evidence, $actor, 'deny provider replay');
    }

    public function test_partial_then_full_refund_preserves_payment_until_confirmed_full_refund(): void
    {
        [$actor, $payment] = $this->fixtures();
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $partial = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 500, 'INR', 'refund:partial',
        ), $actor, 'initiate partial refund');
        $refunds->process($partial, 1, $actor, 'process partial refund');
        $refunds->recordOutcome($partial, 2, new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:refund-partial', 500, 'INR', 'evidence:refund-partial',
        ), $actor, 'confirm partial refund');
        self::assertSame(CommercialPaymentAttemptState::Successful->value,
            DB::table('commercial_payment_attempts')->where('id', $payment->value)->value('state'));

        $fullDefinition = new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 1000, 'INR', 'refund:remaining',
        );
        $full = $refunds->initiate($fullDefinition, $actor, 'initiate remaining refund');
        $fullEvidence = new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:refund-remaining', 1000, 'INR', 'evidence:refund-remaining',
        );
        self::assertSame(2, $refunds->recordOutcome($full, 1, $fullEvidence, $actor, 'confirm remaining refund'));
        $outbox = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::REFUND_SUCCESSFUL)
            ->whereRaw("payload->>'refund_execution_id' = ?", [$full->value])->first();
        self::assertNotNull($outbox);
        self::assertSame([
            'refund_execution_id' => $full->value,
            'payment_id' => DB::table('commercial_payments')->where('payment_attempt_id', $payment->value)->value('id'),
        ], json_decode($outbox->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(2, $refunds->recordOutcome($full, 1, $fullEvidence, $actor, 'replay confirmed full refund'));
        self::assertSame(1, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::REFUND_SUCCESSFUL)
            ->whereRaw("payload->>'refund_execution_id' = ?", [$full->value])->count());
        $paymentRecord = DB::table('commercial_payments')->where('payment_attempt_id', $payment->value)->first();
        self::assertNotNull($paymentRecord);
        $reversal = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$full->value])->first();
        self::assertNotNull($reversal);
        self::assertSame([
            'payment_id' => $paymentRecord->id,
            'execution_id' => $full->value,
            'execution_kind' => 'refund',
        ], json_decode($reversal->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(1, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$full->value])->count());
        self::assertSame(CommercialPaymentAttemptState::ReversedRefunded->value,
            DB::table('commercial_payment_attempts')->where('id', $payment->value)->value('state'));
        self::assertSame(CommercialPaymentAttemptState::ReversedRefunded->value, $paymentRecord->state);
        self::assertSame(2, DB::table('commercial_payment_history')->where('payment_id', $paymentRecord->id)->count());
        try {
            (new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier))
                ->recordOutcome($payment, 1, new CommercialPaymentOutcomeEvidence(
                    CommercialPaymentAttemptState::Successful, 'provider:refund-payment', 1500, 'INR',
                    'evidence:refund-payment',
                ), $actor, 'reject original callback after full refund');
            self::fail('The original payment outcome replay concealed a later full refund.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment outcome is unavailable.', $exception->getMessage());
        }
        $this->deniedOperation = 'commercial_refund_executions.initiate';
        try {
            $refunds->initiate($fullDefinition, $actor, 'deny completed refund replay');
            self::fail('An unauthorized refund initiation replay returned the existing execution.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial refund initiation denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame($full->value, $refunds->initiate($fullDefinition, $actor,
            'replay completed full refund')->value);
        self::assertSame(5, DB::table('commercial_refund_execution_history')
            ->whereIn('refund_execution_id', [$partial->value, $full->value])->count());
        DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$full->value])->delete();
        try {
            $refunds->recordOutcome($full, 1, $fullEvidence, $actor,
                'reject refund replay with missing reversal event');
            self::fail('A successful refund replay concealed its missing reversal event.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment reversal event is unavailable.', $exception->getMessage());
        }
        DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::REFUND_SUCCESSFUL)
            ->whereRaw("payload->>'refund_execution_id' = ?", [$full->value])->delete();
        try {
            $refunds->recordOutcome($full, 1, $fullEvidence, $actor,
                'reject refund replay with missing durable event');
            self::fail('A successful refund replay concealed its missing durable event.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Successful commercial refund event is unavailable.', $exception->getMessage());
        }
    }

    public function test_refund_reservation_idempotency_and_cancellation_prevent_duplicate_effects(): void
    {
        [$actor, $payment] = $this->fixtures();
        $refunds = new CommercialRefundExecutionStore($this);
        $pending = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 1200, 'INR', 'refund:reserved',
        ), $actor, 'reserve refund');
        $same = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 1200, 'INR', 'refund:reserved',
        ), $actor, 'replay refund reservation');
        self::assertSame($pending->value, $same->value);
        try {
            $refunds->initiate(new CommercialRefundExecutionDefinition(
                'main-portal:direct', $payment, 301, 'INR', 'refund:over',
            ), $actor, 'reject reserved over-refund');
            self::fail('A reserved over-refund was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial refund amount exceeds the refundable balance.', $exception->getMessage());
        }
        $refunds->cancel($pending, 1, $actor, 'cancel refund before execution');
        $retry = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 1200, 'INR', 'refund:retry',
        ), $actor, 'retry cancelled refund');
        self::assertNotSame($pending->value, $retry->value);
    }

    public function test_default_fail_closed_verifier_keeps_an_unverified_refund_unresolved(): void
    {
        [$actor, $payment] = $this->fixtures();
        $refunds = new CommercialRefundExecutionStore($this);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 500, 'INR', 'refund:unverified-outcome',
        ), $actor, 'prepare unverified refund outcome');

        try {
            $refunds->recordOutcome($refund, 1, new CommercialRefundExecutionOutcomeEvidence(
                CommercialRefundExecutionState::Successful, 'provider:unverified-refund', 500, 'INR',
                'evidence:unverified-refund',
            ), $actor, 'reject unauthenticated refund outcome');
            self::fail('An unverified refund outcome was recorded.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial execution evidence verification is unavailable.', $exception->getMessage());
        }

        self::assertSame(CommercialRefundExecutionState::Pending->value,
            DB::table('commercial_refund_executions')->where('id', $refund->value)->value('state'));
        self::assertSame(1, DB::table('commercial_refund_execution_history')
            ->where('refund_execution_id', $refund->value)->count());
    }

    public function test_provider_worker_records_exact_success_and_preserves_uncertain_refund_for_reconciliation(): void
    {
        [$actor, $payment] = $this->fixtures();
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 500, 'INR', 'refund:worker-success',
        ), $actor, 'prepare refund worker success');
        $provider = new class implements CommercialRefundProviderAdapter
        {
            public ?CommercialExecutionOutcomeBinding $submitted = null;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): CommercialRefundExecutionOutcomeEvidence
            {
                $this->submitted = $binding;

                return new CommercialRefundExecutionOutcomeEvidence(CommercialRefundExecutionState::Successful,
                    'provider:refund-worker-success', 500, 'INR', 'evidence:refund-worker-success');
            }
        };
        $worker = new CommercialRefundExecutionWorker($refunds, $provider);

        self::assertSame(3, $worker->execute($refund, 1, $actor, 'execute exact refund worker binding'));
        self::assertNotNull($provider->submitted);
        self::assertSame(CommercialRefundExecutionState::Processing->value, $provider->submitted->state);
        self::assertSame($refund->value, $provider->submitted->executionReference);
        self::assertSame(CommercialRefundExecutionState::Successful->value,
            DB::table('commercial_refund_executions')->where('id', $refund->value)->value('state'));

        $unknown = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 300, 'INR', 'refund:worker-unknown',
        ), $actor, 'prepare uncertain refund worker');
        $uncertainProvider = new class implements CommercialRefundProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialRefundExecutionOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $uncertainWorker = new CommercialRefundExecutionWorker($refunds, $uncertainProvider);

        self::assertNull($uncertainWorker->execute($unknown, 1, $actor, 'retain uncertain refund result'));
        self::assertSame(CommercialRefundExecutionState::Processing->value,
            DB::table('commercial_refund_executions')->where('id', $unknown->value)->value('state'));
        self::assertSame(1, $uncertainProvider->calls);

        $responseLost = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 200, 'INR', 'refund:worker-response-lost',
        ), $actor, 'prepare refund after possible provider acceptance');
        $throwingProvider = new class implements CommercialRefundProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialRefundExecutionOutcomeEvidence
            {
                $this->calls++;
                throw new \RuntimeException('Provider accepted refund but response was lost.');
            }
        };
        $throwingWorker = new CommercialRefundExecutionWorker($refunds, $throwingProvider);
        self::assertNull($throwingWorker->execute($responseLost, 1, $actor,
            'retain refund after possible provider acceptance'));
        self::assertSame(CommercialRefundExecutionState::Processing->value,
            $refunds->snapshot($responseLost)['state']);
        try {
            $throwingWorker->execute($responseLost, 2, $actor, 'prevent uncertain refund resubmission');
            self::fail('An uncertain refund was resubmitted after a provider exception.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial refund provider binding is unavailable.', $exception->getMessage());
        }
        self::assertSame(1, $throwingProvider->calls);
        self::assertSame(CommercialRefundExecutionState::Processing->value,
            $refunds->snapshot($responseLost)['state']);
    }

    public function test_reconciliation_inquires_processing_refund_without_resubmitting_and_records_verified_outcome(): void
    {
        [$actor, $payment] = $this->fixtures();
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 300, 'INR', 'refund:reconcile-unknown',
        ), $actor, 'prepare uncertain refund reconciliation');
        self::assertSame(2, $refunds->process($refund, 1, $actor, 'persist refund Processing before lost response'));

        $provider = new class implements CommercialRefundOutcomeInquiryAdapter
        {
            public ?CommercialExecutionOutcomeBinding $inquired = null;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialRefundExecutionOutcomeEvidence
            {
                $this->inquired = $binding;

                return new CommercialRefundExecutionOutcomeEvidence(CommercialRefundExecutionState::Successful,
                    'provider:refund-reconcile', 300, 'INR', 'evidence:refund-reconcile');
            }
        };
        $worker = new CommercialRefundExecutionReconciliationWorker($refunds, $provider);

        self::assertSame(3, $worker->reconcile($refund, 2, $actor, 'reconcile uncertain provider result'));
        self::assertNotNull($provider->inquired);
        self::assertSame($refund->value, $provider->inquired->executionReference);
        self::assertSame(CommercialRefundExecutionState::Processing->value, $provider->inquired->state);
        self::assertSame(CommercialRefundExecutionState::Successful->value,
            DB::table('commercial_refund_executions')->where('id', $refund->value)->value('state'));
    }

    public function test_reconciliation_rejects_wrong_provider_and_leaves_uncertain_outcome_unchanged(): void
    {
        [$actor, $payment] = $this->fixtures();
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 300, 'INR', 'refund:reconcile-wrong-provider',
        ), $actor, 'prepare refund provider binding check');
        $refunds->process($refund, 1, $actor, 'persist refund Processing');
        $provider = new class implements CommercialRefundOutcomeInquiryAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:other';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialRefundExecutionOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };

        try {
            (new CommercialRefundExecutionReconciliationWorker($refunds, $provider))
                ->reconcile($refund, 2, $actor, 'reject mismatched refund provider');
            self::fail('A different provider was allowed to reconcile the refund.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial refund reconciliation binding is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, $provider->calls);
        self::assertSame(CommercialRefundExecutionState::Processing->value,
            DB::table('commercial_refund_executions')->where('id', $refund->value)->value('state'));
    }

    public function test_reconciliation_transport_failure_keeps_refund_unresolved(): void
    {
        [$actor, $payment] = $this->fixtures();
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 200, 'INR', 'refund:reconcile-transport-failure',
        ), $actor, 'prepare refund status inquiry failure');
        $refunds->process($refund, 1, $actor, 'persist Processing before status inquiry');
        $provider = new class implements CommercialRefundOutcomeInquiryAdapter
        {
            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialRefundExecutionOutcomeEvidence
            {
                throw new \RuntimeException('Synthetic inquiry transport failure.');
            }
        };

        self::assertNull((new CommercialRefundExecutionReconciliationWorker($refunds, $provider))
            ->reconcile($refund, 2, $actor, 'retain unresolved refund after inquiry failure'));
        self::assertSame(CommercialRefundExecutionState::Processing->value,
            DB::table('commercial_refund_executions')->where('id', $refund->value)->value('state'));
        self::assertSame(2, DB::table('commercial_refund_execution_history')
            ->where('refund_execution_id', $refund->value)->count());
    }

    public function test_reconciliation_requires_current_authority_before_provider_inquiry(): void
    {
        [$actor, $payment] = $this->fixtures();
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $payment, 200, 'INR', 'refund:reconcile-unauthorized',
        ), $actor, 'prepare unauthorized refund status inquiry');
        $refunds->process($refund, 1, $actor, 'persist refund Processing before unauthorized inquiry');
        $provider = new class implements CommercialRefundOutcomeInquiryAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'method:manual';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialRefundExecutionOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $this->deniedOperation = 'commercial_refund_executions.outcome';

        try {
            (new CommercialRefundExecutionReconciliationWorker($refunds, $provider))
                ->reconcile($refund, 2, $actor, 'deny unauthorized refund status inquiry');
            self::fail('Unauthorized actor reached the refund provider inquiry.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial refund initiation denied.', $exception->getMessage());
        }
        self::assertSame(0, $provider->calls);
        self::assertSame(CommercialRefundExecutionState::Processing->value,
            DB::table('commercial_refund_executions')->where('id', $refund->value)->value('state'));
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier} */
    private function fixtures(): array
    {
        $actor = CanonicalIdentifier::generate();
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:refund-1', 'main-portal:direct',
        ), $actor, 'register refund account');
        $invoice = (new CommercialInvoiceStore($this))->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', 'commercial-account:refund-1', 'INR',
            new DateTimeImmutable('2099-01-01T00:00:00+00:00'), [[
                'line_reference' => 'line:one', 'source_reference' => 'order:refund',
                'product_reference' => 'customer.base', 'product_version' => 1,
                'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 1500,
            ]], new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture',
                'billing:fixture', 'tax:fixture'),
        ), $actor, 'create refund invoice');
        (new CommercialInvoiceStore($this))->issue($invoice, 1, $actor, 'issue refund invoice');
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $payment = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:refund-1',
        ), $actor, 'initiate refund payment');
        $payments->recordOutcome($payment, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:refund-payment', 1500, 'INR', 'evidence:refund-payment',
        ), $actor, 'confirm refund payment');

        return [$actor, $payment];
    }
}
