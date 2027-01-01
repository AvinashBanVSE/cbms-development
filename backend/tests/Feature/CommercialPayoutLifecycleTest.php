<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialEventContracts;
use App\Application\Commercial\CommercialExecutionOutcomeBinding;
use App\Application\Commercial\CommercialPayoutDefinition;
use App\Application\Commercial\CommercialPayoutExecutionReconciliationWorker;
use App\Application\Commercial\CommercialPayoutExecutionWorker;
use App\Application\Commercial\CommercialPayoutOutcomeEvidence;
use App\Application\Commercial\CommercialPayoutOutcomeInquiryAdapter;
use App\Application\Commercial\CommercialPayoutProviderAdapter;
use App\Application\Commercial\CommercialPayoutState;
use App\Application\Commercial\CommercialPayoutStore;
use App\Application\Commercial\CommercialSettlementObligationDefinition;
use App\Application\Commercial\CommercialSettlementObligationStore;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialExecutionOutcomeEvidenceVerifier;
use Tests\TestCase;

final class CommercialPayoutLifecycleTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private ?string $deniedOperation = null;

    public function test_payout_reasons_reject_control_characters_and_malformed_utf8(): void
    {
        $store = new CommercialPayoutStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $actor = CanonicalIdentifier::generate();
        $definition = new CommercialPayoutDefinition(
            'commercial-account:settlement-reason', 'provider:one', 'bank:test', 'INR',
            [['obligation_reference' => 'obligation:one', 'amount_minor' => 1]], 'payout:reason-validation',
        );
        foreach (["line\nbreak", "line\rbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $store->initiate($definition, $actor, $reason);
                self::fail('An invalid payout reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial payout reason is unavailable.', $exception->getMessage());
            }
        }
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial payout initiation denied.');
        }
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_reserves_multiple_obligations_and_requires_verified_payout_outcome(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:settlement-1', 'obligation:one', 'provider:one', 600, 'INR',
        ), $actor, 'register first settlement obligation');
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:settlement-1', 'obligation:two', 'provider:one', 400, 'INR',
        ), $actor, 'register second settlement obligation');

        $definition = new CommercialPayoutDefinition(
            'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR', [
                ['obligation_reference' => 'obligation:one', 'amount_minor' => 600],
                ['obligation_reference' => 'obligation:two', 'amount_minor' => 400],
            ], 'payout:key:one',
        );
        $payout = $payouts->initiate($definition, $actor, 'reserve approved settlement payout');
        $this->deniedOperation = 'commercial_payouts.initiate';
        try {
            $payouts->initiate($definition, $actor, 'deny payout initiation replay');
            self::fail('An unauthorized payout initiation replay returned the existing payout.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payout initiation denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame($payout->value, $payouts->initiate($definition, $actor, 'replay settlement payout')->value);
        $snapshot = $payouts->snapshot($payout);
        self::assertSame(CommercialPayoutState::Pending->value, $snapshot['state']);
        self::assertSame('bank:test', $snapshot['method_reference']);
        self::assertSame('payout:key:one', $snapshot['idempotency_key']);
        self::assertSame([
            ['obligation_reference' => 'obligation:one', 'amount_minor' => 600, 'currency' => 'INR'],
            ['obligation_reference' => 'obligation:two', 'amount_minor' => 400, 'currency' => 'INR'],
        ], $snapshot['allocations']);
        self::assertSame(2, DB::table('commercial_payout_allocations')->where('payout_id', $payout->value)->count());

        $payouts->process($payout, 1, $actor, 'begin verified payout execution');
        $evidence = new CommercialPayoutOutcomeEvidence(
            CommercialPayoutState::Successful, 'provider-payout:one', 1000, 'INR', 'evidence:payout:one',
        );
        self::assertSame(3, $payouts->recordOutcome($payout, 2, $evidence, $actor, 'record confirmed payout'));
        self::assertSame(3, $payouts->recordOutcome($payout, 2, $evidence, $actor, 'replay confirmed payout'));
        $outbox = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYOUT_SUCCESSFUL)
            ->whereRaw("payload->>'payout_id' = ?", [$payout->value])->first();
        self::assertNotNull($outbox);
        self::assertSame(['payout_id' => $payout->value],
            json_decode($outbox->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(1, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYOUT_SUCCESSFUL)
            ->whereRaw("payload->>'payout_id' = ?", [$payout->value])->count());
        self::assertSame(CommercialPayoutState::Successful->value, $payouts->snapshot($payout)['state']);
        self::assertSame(3, DB::table('commercial_payout_history')->where('payout_id', $payout->value)->count());
        DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYOUT_SUCCESSFUL)
            ->whereRaw("payload->>'payout_id' = ?", [$payout->value])->delete();
        try {
            $payouts->recordOutcome($payout, 2, $evidence, $actor, 'reject payout replay with missing event');
            self::fail('A successful payout replay concealed its missing durable event.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Successful commercial payout event is unavailable.', $exception->getMessage());
        }
    }

    public function test_equal_totals_cannot_redirect_payout_or_reuse_provider_execution(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        foreach (['first', 'second'] as $reference) {
            $obligations->register(new CommercialSettlementObligationDefinition(
                'commercial-account:settlement-1', $reference, 'provider:one', 500, 'INR',
            ), $actor, 'register obligation');
        }
        $definition = static fn (string $key, int $first) => new CommercialPayoutDefinition(
            'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR', [
                ['obligation_reference' => 'first', 'amount_minor' => $first],
                ['obligation_reference' => 'second', 'amount_minor' => 500 - $first],
            ], $key,
        );
        $one = $payouts->initiate($definition('key:one', 200), $actor, 'reserve first payout');
        try {
            $payouts->initiate($definition('key:one', 300), $actor, 'reject changed allocations');
            self::fail('Replayed a different distribution.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('idempotency key conflicts', $error->getMessage());
        }
        $two = $payouts->initiate($definition('key:two', 300), $actor, 'reserve second payout');
        $evidence = new CommercialPayoutOutcomeEvidence(CommercialPayoutState::Successful,
            'provider:single-transfer', 500, 'INR', 'evidence:one');
        $payouts->recordOutcome($one, 1, $evidence, $actor, 'record first transfer');
        try {
            $payouts->recordOutcome($two, 1, $evidence, $actor, 'reject duplicate transfer');
            self::fail('Single transfer settled two payouts.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('already recorded', $error->getMessage());
        }
        self::assertSame('pending', $payouts->snapshot($two)['state']);
    }

    public function test_default_fail_closed_verifier_keeps_an_unverified_payout_unresolved(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:settlement-1', 'obligation:unverified', 'provider:one', 500, 'INR',
        ), $actor, 'register unverified payout obligation');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR',
            [['obligation_reference' => 'obligation:unverified', 'amount_minor' => 500]], 'payout:key:unverified',
        ), $actor, 'prepare unverified payout outcome');

        try {
            (new CommercialPayoutStore($this))->recordOutcome($payout, 1, new CommercialPayoutOutcomeEvidence(
                CommercialPayoutState::Successful, 'provider:unverified-payout', 500, 'INR',
                'evidence:unverified-payout',
            ), $actor, 'reject unauthenticated payout outcome');
            self::fail('An unverified payout outcome was recorded.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial execution evidence verification is unavailable.', $exception->getMessage());
        }

        self::assertSame(CommercialPayoutState::Pending->value, $payouts->snapshot($payout)['state']);
        self::assertSame(1, DB::table('commercial_payout_history')->where('payout_id', $payout->value)->count());
    }

    public function test_provider_worker_commits_exact_processing_binding_before_recording_verified_outcome(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:worker', 'obligation:worker', 'provider:worker', 700, 'INR',
        ), $actor, 'register worker payout obligation');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:worker', 'provider:worker', 'bank:worker', 'INR',
            [['obligation_reference' => 'obligation:worker', 'amount_minor' => 700]], 'payout:worker:success',
        ), $actor, 'prepare payout worker success');
        $provider = new class implements CommercialPayoutProviderAdapter
        {
            public ?CommercialExecutionOutcomeBinding $submitted = null;

            public function methodReference(): string
            {
                return 'bank:worker';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): CommercialPayoutOutcomeEvidence
            {
                $this->submitted = $binding;

                return new CommercialPayoutOutcomeEvidence(CommercialPayoutState::Successful,
                    'bank:worker:transfer', 700, 'INR', 'evidence:worker:transfer');
            }
        };
        $worker = new CommercialPayoutExecutionWorker($payouts, $provider);

        self::assertSame(3, $worker->execute($payout, 1, $actor, 'execute exact payout worker binding'));
        self::assertNotNull($provider->submitted);
        self::assertSame(CommercialPayoutState::Processing->value, $provider->submitted->state);
        self::assertSame($payout->value, $provider->submitted->executionReference);
        self::assertSame(CommercialPayoutState::Successful->value, $payouts->snapshot($payout)['state']);
    }

    public function test_provider_worker_leaves_uncertain_payout_processing_without_retry(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:worker-unknown', 'obligation:worker-unknown', 'provider:worker', 500, 'INR',
        ), $actor, 'register uncertain worker payout obligation');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:worker-unknown', 'provider:worker', 'bank:worker', 'INR',
            [['obligation_reference' => 'obligation:worker-unknown', 'amount_minor' => 500]],
            'payout:worker:uncertain',
        ), $actor, 'prepare uncertain payout worker');
        $provider = new class implements CommercialPayoutProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'bank:worker';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialPayoutOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $worker = new CommercialPayoutExecutionWorker($payouts, $provider);

        self::assertNull($worker->execute($payout, 1, $actor, 'retain uncertain payout outcome'));
        self::assertSame(CommercialPayoutState::Processing->value, $payouts->snapshot($payout)['state']);
        self::assertSame(1, $provider->calls);
    }

    public function test_provider_exception_after_possible_acceptance_keeps_payout_uncertain_without_resubmission(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:worker-exception', 'obligation:worker-exception', 'provider:worker', 500, 'INR',
        ), $actor, 'register payout obligation for lost provider response');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:worker-exception', 'provider:worker', 'bank:worker', 'INR',
            [['obligation_reference' => 'obligation:worker-exception', 'amount_minor' => 500]],
            'payout:worker:exception',
        ), $actor, 'prepare payout for lost provider response');
        $provider = new class implements CommercialPayoutProviderAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'bank:worker';
            }

            public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialPayoutOutcomeEvidence
            {
                $this->calls++;
                throw new \RuntimeException('Provider accepted payout but response was lost.');
            }
        };
        $worker = new CommercialPayoutExecutionWorker($payouts, $provider);

        self::assertNull($worker->execute($payout, 1, $actor, 'retain payout after lost provider response'));
        self::assertSame(CommercialPayoutState::Processing->value, $payouts->snapshot($payout)['state']);
        self::assertSame(1, $provider->calls);
        try {
            $worker->execute($payout, 2, $actor, 'prevent payout resubmission after uncertain response');
            self::fail('An uncertain payout was resubmitted after the provider response was lost.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payout provider binding is unavailable.', $exception->getMessage());
        }
        self::assertSame(1, $provider->calls);
        self::assertSame(CommercialPayoutState::Processing->value, $payouts->snapshot($payout)['state']);
    }

    public function test_reconciliation_inquires_exact_processing_payout_and_records_verified_outcome(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:reconcile', 'obligation:reconcile', 'provider:reconcile', 500, 'INR',
        ), $actor, 'register reconciliation payout obligation');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:reconcile', 'provider:reconcile', 'bank:reconcile', 'INR',
            [['obligation_reference' => 'obligation:reconcile', 'amount_minor' => 500]], 'payout:reconcile',
        ), $actor, 'prepare payout reconciliation');
        self::assertSame(2, $payouts->process($payout, 1, $actor, 'persist payout Processing before lost response'));
        $provider = new class implements CommercialPayoutOutcomeInquiryAdapter
        {
            public ?CommercialExecutionOutcomeBinding $inquired = null;

            public function methodReference(): string
            {
                return 'bank:reconcile';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialPayoutOutcomeEvidence
            {
                $this->inquired = $binding;

                return new CommercialPayoutOutcomeEvidence(CommercialPayoutState::Successful,
                    'bank:reconcile:transfer', 500, 'INR', 'evidence:reconcile:transfer');
            }
        };

        self::assertSame(3, (new CommercialPayoutExecutionReconciliationWorker($payouts, $provider))
            ->reconcile($payout, 2, $actor, 'reconcile uncertain payout outcome'));
        self::assertNotNull($provider->inquired);
        self::assertSame($payout->value, $provider->inquired->executionReference);
        self::assertSame(CommercialPayoutState::Processing->value, $provider->inquired->state);
        self::assertSame(CommercialPayoutState::Successful->value, $payouts->snapshot($payout)['state']);
    }

    public function test_reconciliation_transport_failure_keeps_payout_processing(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:reconcile-failure', 'obligation:reconcile-failure', 'provider:reconcile', 400, 'INR',
        ), $actor, 'register reconciliation failure obligation');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:reconcile-failure', 'provider:reconcile', 'bank:reconcile', 'INR',
            [['obligation_reference' => 'obligation:reconcile-failure', 'amount_minor' => 400]],
            'payout:reconcile-failure',
        ), $actor, 'prepare payout status inquiry failure');
        $payouts->process($payout, 1, $actor, 'persist payout Processing before status inquiry');
        $provider = new class implements CommercialPayoutOutcomeInquiryAdapter
        {
            public function methodReference(): string
            {
                return 'bank:reconcile';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialPayoutOutcomeEvidence
            {
                throw new \RuntimeException('Synthetic inquiry transport failure.');
            }
        };

        self::assertNull((new CommercialPayoutExecutionReconciliationWorker($payouts, $provider))
            ->reconcile($payout, 2, $actor, 'retain unresolved payout after inquiry failure'));
        self::assertSame(CommercialPayoutState::Processing->value, $payouts->snapshot($payout)['state']);
    }

    public function test_reconciliation_requires_current_authority_before_provider_inquiry(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:reconcile-denied', 'obligation:reconcile-denied', 'provider:reconcile', 400, 'INR',
        ), $actor, 'register denied reconciliation obligation');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:reconcile-denied', 'provider:reconcile', 'bank:reconcile', 'INR',
            [['obligation_reference' => 'obligation:reconcile-denied', 'amount_minor' => 400]], 'payout:reconcile-denied',
        ), $actor, 'prepare unauthorized payout inquiry');
        $payouts->process($payout, 1, $actor, 'persist payout Processing before unauthorized inquiry');
        $provider = new class implements CommercialPayoutOutcomeInquiryAdapter
        {
            public int $calls = 0;

            public function methodReference(): string
            {
                return 'bank:reconcile';
            }

            public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialPayoutOutcomeEvidence
            {
                $this->calls++;

                return null;
            }
        };
        $this->deniedOperation = 'commercial_payouts.outcome';

        try {
            (new CommercialPayoutExecutionReconciliationWorker($payouts, $provider))
                ->reconcile($payout, 2, $actor, 'deny unauthorized payout inquiry');
            self::fail('Unauthorized actor reached the payout provider inquiry.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payout initiation denied.', $exception->getMessage());
        }
        self::assertSame(0, $provider->calls);
        self::assertSame(CommercialPayoutState::Processing->value, $payouts->snapshot($payout)['state']);
    }

    public function test_database_rejects_a_payout_revision_without_corresponding_history(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:settlement-1', 'obligation:history-guard', 'provider:one', 500, 'INR',
        ), $actor, 'register payout history guard obligation');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR',
            [['obligation_reference' => 'obligation:history-guard', 'amount_minor' => 500]], 'payout:key:history-guard',
        ), $actor, 'create payout for history guard');

        DB::table('commercial_payouts')->where('id', $payout->value)->update(['revision' => 2]);

        $this->expectException(QueryException::class);
        DB::statement('SET CONSTRAINTS commercial_payout_parent_history_alignment IMMEDIATE');
    }

    public function test_database_rejects_a_payout_amount_that_differs_from_its_allocations(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:settlement-1', 'obligation:allocation-guard', 'provider:one', 500, 'INR',
        ), $actor, 'register payout allocation guard obligation');
        $payout = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR',
            [['obligation_reference' => 'obligation:allocation-guard', 'amount_minor' => 500]], 'payout:key:allocation-guard',
        ), $actor, 'create payout for allocation guard');

        DB::table('commercial_payouts')->where('id', $payout->value)->update(['amount_minor' => 400]);

        $this->expectException(QueryException::class);
        DB::statement('SET CONSTRAINTS commercial_payout_parent_allocation_alignment IMMEDIATE');
    }

    public function test_database_rejects_allocations_that_exceed_the_settlement_obligation(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligation = $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:settlement-1', 'obligation:capacity-guard', 'provider:one', 1000, 'INR',
        ), $actor, 'register payout capacity guard obligation');
        $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR',
            [['obligation_reference' => 'obligation:capacity-guard', 'amount_minor' => 600]], 'payout:key:capacity-first',
        ), $actor, 'reserve first payout capacity');

        $payout = CanonicalIdentifier::generate();
        DB::table('commercial_payouts')->insert([
            'id' => $payout->value,
            'context_reference' => 'commercial-account:settlement-1',
            'beneficiary_reference' => 'provider:one',
            'method_reference' => 'bank:test',
            'amount_minor' => 500,
            'currency' => 'INR',
            'idempotency_key' => 'payout:key:capacity-second',
            'state' => CommercialPayoutState::Pending->value,
            'revision' => 1,
            'snapshot' => json_encode(['payout_id' => $payout->value, 'state' => 'pending'], JSON_THROW_ON_ERROR),
            'actor_reference' => $actor->value,
            'reason' => 'create over-allocated payout fixture',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('commercial_payout_allocations')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'payout_id' => $payout->value,
            'obligation_id' => $obligation->value,
            'amount_minor' => 500,
            'currency' => 'INR',
            'created_at' => now(),
        ]);

        $this->expectException(QueryException::class);
        DB::statement('SET CONSTRAINTS commercial_allocation_obligation_capacity_guard IMMEDIATE');
    }

    public function test_rejects_wrong_beneficiary_and_over_allocation_while_cancel_releases_reservation(): void
    {
        [$actor, $obligations, $payouts] = $this->fixtures();
        $obligations->register(new CommercialSettlementObligationDefinition(
            'commercial-account:settlement-1', 'obligation:one', 'provider:one', 500, 'INR',
        ), $actor, 'register bounded settlement obligation');

        try {
            $payouts->initiate(new CommercialPayoutDefinition(
                'commercial-account:settlement-1', 'provider:two', 'bank:test', 'INR',
                [['obligation_reference' => 'obligation:one', 'amount_minor' => 100]], 'payout:key:wrong-beneficiary',
            ), $actor, 'reject wrong payout beneficiary');
            self::fail('A payout for the wrong beneficiary was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payout obligation is unavailable.', $exception->getMessage());
        }

        $first = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR',
            [['obligation_reference' => 'obligation:one', 'amount_minor' => 400]], 'payout:key:first',
        ), $actor, 'reserve first payout');
        $payouts->cancel($first, 1, $actor, 'cancel before payout execution');

        $second = $payouts->initiate(new CommercialPayoutDefinition(
            'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR',
            [['obligation_reference' => 'obligation:one', 'amount_minor' => 500]], 'payout:key:second',
        ), $actor, 'reserve released obligation');
        self::assertSame(CommercialPayoutState::Pending->value, $payouts->snapshot($second)['state']);

        try {
            $payouts->initiate(new CommercialPayoutDefinition(
                'commercial-account:settlement-1', 'provider:one', 'bank:test', 'INR',
                [['obligation_reference' => 'obligation:one', 'amount_minor' => 1]], 'payout:key:third',
            ), $actor, 'reject over allocated obligation');
            self::fail('An over-allocated payout was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payout allocation exceeds the available obligation.', $exception->getMessage());
        }
    }

    /** @return array{CanonicalIdentifier,CommercialSettlementObligationStore,CommercialPayoutStore} */
    private function fixtures(): array
    {
        $actor = CanonicalIdentifier::generate();

        return [$actor, new CommercialSettlementObligationStore($this),
            new CommercialPayoutStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier)];
    }
}
