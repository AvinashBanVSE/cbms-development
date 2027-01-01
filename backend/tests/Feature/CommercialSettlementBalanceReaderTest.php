<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialPayoutDefinition;
use App\Application\Commercial\CommercialPayoutOutcomeEvidence;
use App\Application\Commercial\CommercialPayoutState;
use App\Application\Commercial\CommercialPayoutStore;
use App\Application\Commercial\CommercialSettlementBalanceReader;
use App\Application\Commercial\CommercialSettlementObligationDefinition;
use App\Application\Commercial\CommercialSettlementObligationStore;
use App\Application\Commercial\CommercialSettlementReconciliationDefinition;
use App\Application\Commercial\CommercialSettlementReconciliationStore;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialExecutionOutcomeEvidenceVerifier;
use Tests\TestCase;

final class CommercialSettlementBalanceReaderTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private bool $denyObligationRegistration = false;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($this->denyObligationRegistration && $operation === 'commercial_settlement_obligations.register') {
            throw new InvalidArgumentException('Commercial settlement obligation registration denied.');
        }
    }

    public function test_derives_reserved_settled_and_outstanding_amounts_from_payout_states(): void
    {
        [$actor, $obligation, $payouts] = $this->fixture();
        $reader = new CommercialSettlementBalanceReader;

        $initial = $reader->read('provider.main', 'obligation.1');
        self::assertSame(1000, $initial->amountMinor);
        self::assertSame(400, $initial->reservedMinor);
        self::assertSame(0, $initial->settledMinor);
        self::assertSame('unsettled', $initial->status());

        $payoutStore = new CommercialPayoutStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $payoutStore->process($payouts[0], 1, $actor, 'process first settlement');
        $reserved = $reader->read('provider.main', 'obligation.1');
        self::assertSame(400, $reserved->reservedMinor);
        self::assertSame(1000, $reserved->outstandingMinor);

        $payoutStore->recordOutcome($payouts[0], 2, new CommercialPayoutOutcomeEvidence(
            CommercialPayoutState::Successful, 'provider.payout.1', 400, 'INR', 'evidence.payout.1',
        ), $actor, 'confirm first settlement');
        $settled = $reader->read('provider.main', 'obligation.1');
        self::assertSame(0, $settled->reservedMinor);
        self::assertSame(400, $settled->settledMinor);
        self::assertSame(600, $settled->outstandingMinor);
        self::assertSame('partially_settled', $settled->status());

        $second = $payoutStore->initiate(new CommercialPayoutDefinition(
            'provider.main', 'provider.beneficiary', 'bank.method', 'INR',
            [['obligation_reference' => 'obligation.1', 'amount_minor' => 600]], 'payout.2',
        ), $actor, 'initiate final settlement');
        $payoutStore->recordOutcome($second, 1, new CommercialPayoutOutcomeEvidence(
            CommercialPayoutState::Successful, 'provider.payout.2', 600, 'INR', 'evidence.payout.2',
        ), $actor, 'confirm final settlement');
        $complete = $reader->read('provider.main', 'obligation.1');
        self::assertSame(1000, $complete->settledMinor);
        self::assertSame(0, $complete->outstandingMinor);
        self::assertSame('fully_settled', $complete->status());
    }

    public function test_failed_payout_does_not_extinguish_the_underlying_obligation(): void
    {
        [$actor, , $payouts] = $this->fixture();
        $store = new CommercialPayoutStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $store->process($payouts[0], 1, $actor, 'process failed settlement');
        $store->recordOutcome($payouts[0], 2, new CommercialPayoutOutcomeEvidence(
            CommercialPayoutState::Failed, 'provider.payout.failed', 400, 'INR', 'evidence.payout.failed',
        ), $actor, 'record failed settlement');

        $balance = (new CommercialSettlementBalanceReader)->read('provider.main', 'obligation.1');
        self::assertSame(0, $balance->reservedMinor);
        self::assertSame(0, $balance->settledMinor);
        self::assertSame(1000, $balance->outstandingMinor);
        self::assertSame('unsettled', $balance->status());
    }

    public function test_rejects_a_settlement_total_that_exceeds_supported_integer_precision(): void
    {
        $actor = CanonicalIdentifier::generate();
        $obligation = (new CommercialSettlementObligationStore($this))->register(
            new CommercialSettlementObligationDefinition(
                'provider.precision', 'obligation.precision', 'provider.beneficiary', PHP_INT_MAX, 'INR',
            ), $actor, 'register precision boundary obligation');
        $allocationAmount = intdiv(PHP_INT_MAX, 2) + 1;

        foreach ([1, 2] as $number) {
            $payout = CanonicalIdentifier::generate();
            $idempotencyKey = 'payout.precision.'.$number;
            $snapshot = [
                'payout_id' => $payout->value,
                'context_reference' => 'provider.precision',
                'beneficiary_reference' => 'provider.beneficiary',
                'method_reference' => 'bank.method',
                'currency' => 'INR',
                'amount_minor' => $allocationAmount,
                'idempotency_key' => $idempotencyKey,
                'allocations' => [['obligation_reference' => 'obligation.precision',
                    'amount_minor' => $allocationAmount]],
                'state' => CommercialPayoutState::Pending->value,
            ];
            DB::table('commercial_payouts')->insert([
                'id' => $payout->value,
                'context_reference' => 'provider.precision',
                'beneficiary_reference' => 'provider.beneficiary',
                'method_reference' => 'bank.method',
                'amount_minor' => $allocationAmount,
                'currency' => 'INR',
                'idempotency_key' => $idempotencyKey,
                'state' => CommercialPayoutState::Pending->value,
                'revision' => 1,
                'outcome_provider_reference' => null,
                'outcome_evidence_reference' => null,
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
                'actor_reference' => $actor->value,
                'reason' => 'precision boundary fixture',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('commercial_payout_allocations')->insert([
                'id' => CanonicalIdentifier::generate()->value,
                'payout_id' => $payout->value,
                'obligation_id' => $obligation->value,
                'amount_minor' => $allocationAmount,
                'currency' => 'INR',
                'created_at' => now(),
            ]);
        }

        $this->expectExceptionMessage('Settlement reserved amount is unavailable.');
        (new CommercialSettlementBalanceReader)->read('provider.precision', 'obligation.precision');
    }

    public function test_settlement_obligation_registration_is_idempotent_and_snapshot_is_complete(): void
    {
        $actor = CanonicalIdentifier::generate();
        $definition = new CommercialSettlementObligationDefinition(
            'provider.edge', 'obligation.edge', 'provider.beneficiary', 1250, 'INR',
        );
        $store = new CommercialSettlementObligationStore($this);
        $obligation = $store->register($definition, $actor, 'register edge settlement obligation');

        self::assertSame($obligation->value, $store->register(
            $definition, $actor, 'replay edge settlement obligation',
        )->value);
        self::assertSame([
            'obligation_id' => $obligation->value,
            'context_reference' => 'provider.edge',
            'obligation_reference' => 'obligation.edge',
            'beneficiary_reference' => 'provider.beneficiary',
            'amount_minor' => 1250,
            'currency' => 'INR',
        ], $store->snapshot($obligation));
    }

    public function test_settlement_obligation_registration_replay_rechecks_authority_without_duplicates(): void
    {
        $actor = CanonicalIdentifier::generate();
        $definition = new CommercialSettlementObligationDefinition(
            'provider.replay', 'obligation.replay', 'provider.beneficiary', 1250, 'INR',
        );
        $store = new CommercialSettlementObligationStore($this);
        $obligation = $store->register($definition, $actor, 'register replay settlement');

        $this->denyObligationRegistration = true;
        try {
            $store->register($definition, $actor, 'deny settlement registration replay');
            self::fail('An unauthorized settlement obligation replay returned its identity.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial settlement obligation registration denied.', $exception->getMessage());
        }

        $this->denyObligationRegistration = false;
        self::assertSame($obligation->value, $store->register($definition, $actor,
            'authorize settlement registration replay')->value);
        self::assertSame(1, DB::table('commercial_settlement_obligations')->where('id', $obligation->value)->count());
    }

    public function test_settlement_obligations_reject_direct_database_updates(): void
    {
        $actor = CanonicalIdentifier::generate();
        $obligation = (new CommercialSettlementObligationStore($this))->register(
            new CommercialSettlementObligationDefinition(
                'provider.immutable.update', 'obligation.immutable.update', 'provider.beneficiary', 1250, 'INR',
            ), $actor, 'register immutable update settlement obligation');

        $this->expectException(QueryException::class);
        DB::table('commercial_settlement_obligations')->where('id', $obligation->value)->update(['amount_minor' => 1251]);
    }

    public function test_settlement_obligations_reject_direct_database_deletes(): void
    {
        $actor = CanonicalIdentifier::generate();
        $obligation = (new CommercialSettlementObligationStore($this))->register(
            new CommercialSettlementObligationDefinition(
                'provider.immutable.delete', 'obligation.immutable.delete', 'provider.beneficiary', 1250, 'INR',
            ), $actor, 'register immutable delete settlement obligation');

        $this->expectException(QueryException::class);
        DB::table('commercial_settlement_obligations')->where('id', $obligation->value)->delete();
    }

    public function test_settlement_obligations_reject_direct_database_truncation(): void
    {
        $actor = CanonicalIdentifier::generate();
        (new CommercialSettlementObligationStore($this))->register(
            new CommercialSettlementObligationDefinition(
                'provider.immutable.truncate', 'obligation.immutable.truncate', 'provider.beneficiary', 1250, 'INR',
            ), $actor, 'register immutable truncate settlement obligation');

        $this->expectException(QueryException::class);
        DB::table('commercial_settlement_obligations')->truncate();
    }

    public function test_settlement_reconciliation_binds_pending_and_confirmed_payouts_to_the_obligation(): void
    {
        [$actor, $obligation, $payouts] = $this->fixture();
        $payoutStore = new CommercialPayoutStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $payoutStore->recordOutcome($payouts[0], 1, new CommercialPayoutOutcomeEvidence(
            CommercialPayoutState::Successful, 'provider.reconcile.first', 400, 'INR', 'evidence.reconcile.first',
        ), $actor, 'confirm partial settlement before reconciliation');
        $pending = $payoutStore->initiate(new CommercialPayoutDefinition(
            'provider.main', 'provider.beneficiary', 'bank.method', 'INR',
            [['obligation_reference' => 'obligation.1', 'amount_minor' => 600]], 'payout.reconcile.pending',
        ), $actor, 'reserve remaining settlement before reconciliation');

        $definition = new CommercialSettlementReconciliationDefinition(
            'provider.main', 'obligation.1', 'reconciliation:obligation.1',
        );
        $reconciliations = new CommercialSettlementReconciliationStore($this);
        $reconciliation = $reconciliations->reconcileObligation($definition, $actor,
            'reconcile confirmed and pending settlement');
        $report = $reconciliations->report($reconciliation);

        self::assertSame('uncertain', $report['outcome']);
        self::assertSame(1000, $report['expected_minor']);
        self::assertSame(600, $report['reserved_minor']);
        self::assertSame(400, $report['settled_minor']);
        self::assertSame(600, $report['outstanding_minor']);
        self::assertIsArray($report['unresolved']);
        self::assertCount(1, $report['unresolved']);
        self::assertIsArray($report['unresolved'][0]);
        self::assertSame($pending->value, $report['unresolved'][0]['payout_id']);
        self::assertSame($reconciliation->value, $reconciliations->reconcileObligation($definition, $actor,
            'replay unchanged settlement reconciliation')->value);

        $payoutStore->process($pending, 1, $actor, 'mark payout processing after reconciliation');
        $this->expectExceptionMessage('Commercial settlement reconciliation reference conflicts.');
        $reconciliations->reconcileObligation($definition, $actor,
            'reject stale settlement reconciliation after payout state changes');
    }

    public function test_settlement_reconciliation_does_not_accept_a_payout_state_without_matching_history(): void
    {
        [$actor, , $payouts] = $this->fixture();
        DB::table('commercial_payouts')->where('id', $payouts[0]->value)->update(['revision' => 2]);

        $reconciliations = new CommercialSettlementReconciliationStore($this);
        $report = $reconciliations->report($reconciliations->reconcileObligation(
            new CommercialSettlementReconciliationDefinition('provider.main', 'obligation.1',
                'reconciliation:missing-payout-history'),
            $actor,
            'flag payout state without immutable history',
        ));

        self::assertSame('exception', $report['outcome']);
        self::assertSame(0, $report['reserved_minor']);
        self::assertSame(0, $report['settled_minor']);
        self::assertSame(1000, $report['outstanding_minor']);
        self::assertSame([['kind' => 'payout_history_mismatch', 'payout_id' => $payouts[0]->value]],
            $report['exceptions']);
    }

    public function test_settlement_reconciliation_rejects_control_characters_and_malformed_utf8_in_reasons(): void
    {
        $store = new CommercialSettlementReconciliationStore($this);
        $actor = CanonicalIdentifier::generate();
        $definition = new CommercialSettlementReconciliationDefinition(
            'provider.reason', 'obligation.reason', 'reconciliation:reason-validation',
        );
        foreach (["line\nbreak", "line\rbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $store->reconcileObligation($definition, $actor, $reason);
                self::fail('An invalid settlement reconciliation reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial settlement reconciliation reason is unavailable.',
                    $exception->getMessage());
            }
        }
    }

    public function test_settlement_obligation_rejects_conflicts_invalid_reasons_and_missing_snapshots(): void
    {
        $actor = CanonicalIdentifier::generate();
        $definition = new CommercialSettlementObligationDefinition(
            'provider.conflict', 'obligation.conflict', 'provider.beneficiary', 1250, 'INR',
        );
        $store = new CommercialSettlementObligationStore($this);
        $store->register($definition, $actor, 'register conflict baseline');

        $conflicting = new CommercialSettlementObligationDefinition(
            'provider.conflict', 'obligation.conflict', 'provider.other', 1250, 'INR',
        );
        $this->expectExceptionMessage('Commercial settlement obligation conflicts.');
        $store->register($conflicting, $actor, 'reject conflicting settlement');
    }

    public function test_settlement_obligation_rejects_invalid_reason_and_unknown_identity(): void
    {
        $actor = CanonicalIdentifier::generate();
        $definition = new CommercialSettlementObligationDefinition(
            'provider.reason', 'obligation.reason', 'provider.beneficiary', 1250, 'INR',
        );
        $store = new CommercialSettlementObligationStore($this);

        foreach ([' invalid reason', "line\nbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $store->register($definition, $actor, $reason);
                self::fail('An invalid settlement reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial settlement reason is unavailable.', $exception->getMessage());
            }
        }

        $this->expectExceptionMessage('Commercial settlement obligation is unavailable.');
        $store->snapshot(CanonicalIdentifier::generate());
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,list<CanonicalIdentifier>} */
    private function fixture(): array
    {
        $actor = CanonicalIdentifier::generate();
        $obligation = (new CommercialSettlementObligationStore($this))->register(
            new CommercialSettlementObligationDefinition(
                'provider.main', 'obligation.1', 'provider.beneficiary', 1000, 'INR',
            ), $actor, 'register settlement obligation');
        $store = new CommercialPayoutStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $first = $store->initiate(new CommercialPayoutDefinition(
            'provider.main', 'provider.beneficiary', 'bank.method', 'INR',
            [['obligation_reference' => 'obligation.1', 'amount_minor' => 400]], 'payout.1',
        ), $actor, 'initiate first settlement');

        return [$actor, $obligation, [$first]];
    }
}
