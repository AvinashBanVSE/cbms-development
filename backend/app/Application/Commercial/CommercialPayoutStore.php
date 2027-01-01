<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists provider-neutral payout attempts and authoritative outcome evidence. */
final readonly class CommercialPayoutStore
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CommercialExecutionOutcomeEvidenceVerifier $outcomeVerifier = new FailClosedCommercialExecutionOutcomeEvidenceVerifier,
    ) {}

    public function initiate(
        CommercialPayoutDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->lock('payout:'.$definition->contextReference.':'.$definition->idempotencyKey);
            $existing = DB::table('commercial_payouts')
                ->where('context_reference', $definition->contextReference)
                ->where('idempotency_key', $definition->idempotencyKey)->first();
            if ($existing !== null) {
                if ($this->stringValue($this->rowValue($existing, 'beneficiary_reference'), 'Payout beneficiary')
                        !== $definition->beneficiaryReference
                    || $this->stringValue($this->rowValue($existing, 'method_reference'), 'Payout method')
                        !== $definition->methodReference
                    || $this->integerValue($this->rowValue($existing, 'amount_minor')) !== $definition->totalMinor()) {
                    throw new InvalidArgumentException('Commercial payout idempotency key conflicts.');
                }

                $id = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial payout identity'));
                $stored = DB::table('commercial_payout_allocations as allocations')
                    ->join('commercial_settlement_obligations as obligations', 'obligations.id', '=', 'allocations.obligation_id')
                    ->where('allocations.payout_id', $id->value)
                    ->where('obligations.context_reference', $definition->contextReference)
                    ->where('obligations.beneficiary_reference', $definition->beneficiaryReference)
                    ->where('allocations.currency', $definition->currency)
                    ->pluck('allocations.amount_minor', 'obligations.obligation_reference');
                if ($stored->count() !== count($definition->allocations)) {
                    throw new InvalidArgumentException('Commercial payout idempotency key conflicts.');
                }
                foreach ($definition->allocations as $allocation) {
                    if ($this->integerValue($stored->get($allocation['obligation_reference'])) !== $allocation['amount_minor']) {
                        throw new InvalidArgumentException('Commercial payout idempotency key conflicts.');
                    }
                }
                $this->authority->verify('commercial_payouts.initiate', $actor, [], $this->snapshot($id), $reason);

                return $id;
            }

            $obligations = [];
            foreach ($definition->allocations as $allocation) {
                $obligation = DB::table('commercial_settlement_obligations')
                    ->where('context_reference', $definition->contextReference)
                    ->where('obligation_reference', $allocation['obligation_reference'])
                    ->lockForUpdate()->first();
                if ($obligation === null
                    || $this->stringValue($this->rowValue($obligation, 'beneficiary_reference'), 'Settlement beneficiary')
                        !== $definition->beneficiaryReference
                    || $this->stringValue($this->rowValue($obligation, 'currency'), 'Settlement currency')
                        !== $definition->currency) {
                    throw new InvalidArgumentException('Commercial payout obligation is unavailable.');
                }
                $reserved = $this->reservedAmount($this->stringValue($this->rowValue($obligation, 'id'),
                    'Settlement obligation identity'));
                $amount = $allocation['amount_minor'];
                $obligationAmount = $this->integerValue($this->rowValue($obligation, 'amount_minor'));
                if ($amount > $obligationAmount || $reserved > $obligationAmount - $amount) {
                    throw new InvalidArgumentException('Commercial payout allocation exceeds the available obligation.');
                }
                $obligations[] = [
                    'id' => $this->stringValue($this->rowValue($obligation, 'id'), 'Settlement obligation identity'),
                    'amount_minor' => $amount,
                ];
            }

            $id = CanonicalIdentifier::generate();
            $snapshot = [
                'payout_id' => $id->value,
                'context_reference' => $definition->contextReference,
                'beneficiary_reference' => $definition->beneficiaryReference,
                'method_reference' => $definition->methodReference,
                'currency' => $definition->currency,
                'amount_minor' => $definition->totalMinor(),
                'idempotency_key' => $definition->idempotencyKey,
                'allocations' => $definition->allocations,
                'state' => CommercialPayoutState::Pending->value,
            ];
            $this->authority->verify('commercial_payouts.initiate', $actor, [], $snapshot, $reason);
            DB::table('commercial_payouts')->insert([
                'id' => $id->value,
                'context_reference' => $definition->contextReference,
                'beneficiary_reference' => $definition->beneficiaryReference,
                'method_reference' => $definition->methodReference,
                'amount_minor' => $definition->totalMinor(),
                'currency' => $definition->currency,
                'idempotency_key' => $definition->idempotencyKey,
                'state' => CommercialPayoutState::Pending->value,
                'revision' => 1,
                'snapshot' => $this->encode($snapshot),
                'actor_reference' => $actor->value,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            foreach ($obligations as $obligation) {
                DB::table('commercial_payout_allocations')->insert([
                    'id' => CanonicalIdentifier::generate()->value,
                    'payout_id' => $id->value,
                    'obligation_id' => $obligation['id'],
                    'amount_minor' => $obligation['amount_minor'],
                    'currency' => $definition->currency,
                    'created_at' => now(),
                ]);
            }
            $this->history($id->value, 1, CommercialPayoutState::Pending, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function process(CanonicalIdentifier $payout, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return $this->transition($payout, $expectedRevision, CommercialPayoutState::Processing, $actor, $reason);
    }

    public function executionBinding(CanonicalIdentifier $payout): CommercialExecutionOutcomeBinding
    {
        $row = DB::table('commercial_payouts')->where('id', $payout->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial payout execution is unavailable.');
        }

        return $this->outcomeBinding($row);
    }

    /** Recheck current authority before a read-only provider inquiry on an uncertain disbursement. */
    public function authorizeOutcomeInquiry(CanonicalIdentifier $payout, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): void
    {
        $this->requireReason($reason);
        DB::transaction(function () use ($payout, $expectedRevision, $actor, $reason): void {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_payouts')->where('id', $payout->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Commercial payout reconciliation is unavailable.');
            }
            $binding = $this->outcomeBinding($row);
            if ($binding->state !== CommercialPayoutState::Processing->value
                || $binding->revision !== $expectedRevision) {
                throw new InvalidArgumentException('Commercial payout reconciliation binding is unavailable.');
            }
            $snapshot = $binding->toArray();
            $this->authority->verify('commercial_payouts.outcome', $actor,
                $snapshot, $snapshot, $reason);
        }, 3);
    }

    public function cancel(CanonicalIdentifier $payout, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return $this->transition($payout, $expectedRevision, CommercialPayoutState::Cancelled, $actor, $reason);
    }

    public function recordOutcome(CanonicalIdentifier $payout, int $expectedRevision,
        CommercialPayoutOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);
        $observed = DB::table('commercial_payouts')->where('id', $payout->value)->first();
        if ($observed === null) {
            throw new InvalidArgumentException('Commercial payout outcome is unavailable.');
        }
        if ($this->isExactRecordedOutcome($observed, $expectedRevision, $evidence)) {
            return $this->replayRecordedOutcome($payout, $expectedRevision, $evidence, $actor, $reason);
        }
        $binding = $this->outcomeBinding($observed);
        if (! in_array($binding->state, [CommercialPayoutState::Pending->value,
            CommercialPayoutState::Processing->value], true)
            || $binding->revision !== $expectedRevision
            || $binding->amountMinor !== $evidence->amountMinor
            || $binding->currency !== $evidence->currency) {
            throw new InvalidArgumentException('Commercial payout outcome is unavailable.');
        }
        $this->outcomeVerifier->verify($binding, $evidence->outcome->value, $evidence->providerReference,
            $evidence->amountMinor, $evidence->currency, $evidence->evidenceReference);

        $write = function () use ($payout, $expectedRevision, $evidence, $actor, $reason, $binding): int {
            return DB::transaction(function () use ($payout, $expectedRevision, $evidence, $actor, $reason, $binding): int {
                SecurityChangeFence::acquire();
                $row = DB::table('commercial_payouts')->where('id', $payout->value)->lockForUpdate()->first();
                if ($row === null) {
                    throw new InvalidArgumentException('Commercial payout is unavailable for transition.');
                }
                if ($this->isExactRecordedOutcome($row, $expectedRevision, $evidence)) {
                    return $this->authorizeRecordedOutcomeReplay($row, $expectedRevision, $evidence, $actor, $reason);
                }
                if ($this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
                    throw new InvalidArgumentException('Commercial payout is unavailable for transition.');
                }
                if ($this->outcomeBinding($row)->toArray() !== $binding->toArray()) {
                    throw new InvalidArgumentException('Commercial payout outcome is unavailable.');
                }
                $state = CommercialPayoutState::from($this->stringValue($this->rowValue($row, 'state'), 'Payout state'));
                if (! in_array($state, [CommercialPayoutState::Pending, CommercialPayoutState::Processing], true)
                    || $this->integerValue($this->rowValue($row, 'amount_minor')) !== $evidence->amountMinor
                    || $this->stringValue($this->rowValue($row, 'currency'), 'Payout currency') !== $evidence->currency) {
                    throw new InvalidArgumentException('Commercial payout outcome is unavailable.');
                }
                // 11.12: one external execution must not settle another instruction.
                $context = $this->stringValue($this->rowValue($row, 'context_reference'), 'Payout context');
                $method = $this->stringValue($this->rowValue($row, 'method_reference'), 'Payout method');
                $this->lock('payout-execution:'.$context.':'.$method.':'.$evidence->providerReference);
                if (DB::table('commercial_payouts')->where('context_reference', $context)
                    ->where('method_reference', $method)
                    ->where('outcome_provider_reference', $evidence->providerReference)->exists()) {
                    throw new InvalidArgumentException('Commercial payout execution is already recorded.');
                }
                $next = $expectedRevision + 1;
                $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial payout identity');
                $snapshot = [
                    'payout_id' => $id,
                    'provider_reference' => $evidence->providerReference,
                    'evidence_reference' => $evidence->evidenceReference,
                    'outcome' => $evidence->outcome->value,
                    'revision' => $next,
                ];
                $this->authority->verify('commercial_payouts.outcome', $actor,
                    ['payout_id' => $id, 'state' => $state->value, 'revision' => $expectedRevision], $snapshot, $reason);
                DB::table('commercial_payouts')->where('id', $id)->update([
                    'state' => $evidence->outcome->value,
                    'revision' => $next,
                    'outcome_provider_reference' => $evidence->providerReference,
                    'outcome_evidence_reference' => $evidence->evidenceReference,
                    'actor_reference' => $actor->value,
                    'reason' => $reason,
                    'updated_at' => now(),
                ]);
                $this->history($id, $next, $evidence->outcome, $actor, $reason, $snapshot);

                return $next;
            }, 3);
        };

        if ($evidence->outcome !== CommercialPayoutState::Successful) {
            return $write();
        }

        $execution = app(ExecutionTransaction::class);
        $revision = $execution->execute(
            'commercial',
            'commercial.payout.outcome',
            'payout:'.$payout->value,
            'revision:'.$expectedRevision,
            hash('sha256', json_encode([
                $payout->value, $expectedRevision, $evidence->outcome->value, $evidence->providerReference,
                $evidence->amountMinor, $evidence->currency, $evidence->evidenceReference,
            ], JSON_THROW_ON_ERROR)),
            $actor->value,
            function (string $executionAttempt) use ($payout, $write, $execution): string {
                $revision = $write();
                $execution->recordEvent($executionAttempt, CommercialEventContracts::PAYOUT_SUCCESSFUL,
                    'commercial', ['payout_id' => $payout->value]);

                return (string) $revision;
            },
            onCommittedReplay: function () use ($payout, $expectedRevision, $evidence, $actor, $reason): void {
                $this->replayRecordedOutcome($payout, $expectedRevision, $evidence, $actor, $reason);
            },
        );

        return (int) $revision;
    }

    private function isExactRecordedOutcome(object $row, int $expectedRevision,
        CommercialPayoutOutcomeEvidence $evidence): bool
    {
        return (new CommercialExecutionOutcomeReplayGuard)->matches(
            $row, 'commercial_payout_history', 'payout_id', 'payout_id', $expectedRevision,
            $evidence->outcome->value, $evidence->providerReference, $evidence->amountMinor,
            $evidence->currency, $evidence->evidenceReference,
        );
    }

    private function replayRecordedOutcome(CanonicalIdentifier $payout, int $expectedRevision,
        CommercialPayoutOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        return DB::transaction(function () use ($payout, $expectedRevision, $evidence, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_payouts')->where('id', $payout->value)->lockForUpdate()->first();
            if ($row === null || ! $this->isExactRecordedOutcome($row, $expectedRevision, $evidence)) {
                throw new InvalidArgumentException('Commercial payout outcome replay conflicts.');
            }
            if ($evidence->outcome === CommercialPayoutState::Successful) {
                $this->assertPayoutSuccessEvent($payout);
            }

            return $this->authorizeRecordedOutcomeReplay($row, $expectedRevision, $evidence, $actor, $reason);
        }, 3);
    }

    private function assertPayoutSuccessEvent(CanonicalIdentifier $payout): void
    {
        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYOUT_SUCCESSFUL)
            ->whereRaw("payload->>'payout_id' = ?", [$payout->value])->get(['payload']);
        if ($events->count() > 1) {
            throw new InvalidArgumentException('Successful commercial payout event is ambiguous.');
        }
        $event = $events->first();
        if ($event === null) {
            throw new InvalidArgumentException('Successful commercial payout event is unavailable.');
        }
        $payload = json_decode($this->stringValue($event->payload,
            'Successful commercial payout event payload'), true, 512, JSON_THROW_ON_ERROR);
        if ($payload !== ['payout_id' => $payout->value]) {
            throw new InvalidArgumentException('Successful commercial payout event conflicts.');
        }
    }

    private function authorizeRecordedOutcomeReplay(object $row, int $expectedRevision,
        CommercialPayoutOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial payout identity');
        $revision = $expectedRevision + 1;
        $snapshot = ['payout_id' => $id, 'provider_reference' => $evidence->providerReference,
            'evidence_reference' => $evidence->evidenceReference, 'outcome' => $evidence->outcome->value,
            'revision' => $revision, 'replay' => true];
        $this->authority->verify('commercial_payouts.outcome', $actor,
            ['payout_id' => $id, 'state' => $evidence->outcome->value, 'revision' => $revision], $snapshot, $reason);

        return $revision;
    }

    private function outcomeBinding(object $row): CommercialExecutionOutcomeBinding
    {
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial payout identity');
        $allocationRows = DB::table('commercial_payout_allocations as allocations')
            ->join('commercial_settlement_obligations as obligations', 'obligations.id', '=', 'allocations.obligation_id')
            ->where('allocations.payout_id', $id)
            ->orderBy('allocations.id')
            ->get(['obligations.obligation_reference', 'allocations.amount_minor', 'allocations.currency'])
            ->map(fn (object $allocation): array => [
                'obligation_reference' => $this->stringValue($allocation->obligation_reference,
                    'Settlement obligation reference'),
                'amount_minor' => $this->integerValue($allocation->amount_minor),
                'currency' => $this->stringValue($allocation->currency, 'Settlement allocation currency'),
            ])->all();
        $allocations = array_values($allocationRows);

        return new CommercialExecutionOutcomeBinding(
            'payout', $id,
            $this->stringValue($this->rowValue($row, 'context_reference'), 'Payout context'),
            $this->stringValue($this->rowValue($row, 'beneficiary_reference'), 'Payout beneficiary'),
            $this->stringValue($this->rowValue($row, 'method_reference'), 'Payout method'),
            $this->integerValue($this->rowValue($row, 'amount_minor')),
            $this->stringValue($this->rowValue($row, 'currency'), 'Payout currency'),
            $this->stringValue($this->rowValue($row, 'state'), 'Payout state'),
            $this->integerValue($this->rowValue($row, 'revision')),
            $allocations,
        );
    }

    /** @return array<string,mixed> */
    public function snapshot(CanonicalIdentifier $payout): array
    {
        $row = DB::table('commercial_payouts')->where('id', $payout->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial payout is unavailable.');
        }

        $allocations = DB::table('commercial_payout_allocations as allocations')
            ->join('commercial_settlement_obligations as obligations', 'obligations.id', '=', 'allocations.obligation_id')
            ->where('allocations.payout_id', $payout->value)
            ->orderBy('allocations.id')
            ->get(['obligations.obligation_reference', 'allocations.amount_minor', 'allocations.currency'])
            ->map(fn (object $allocation): array => [
                'obligation_reference' => $allocation->obligation_reference,
                'amount_minor' => $this->integerValue($allocation->amount_minor),
                'currency' => $allocation->currency,
            ])->all();

        return [
            'payout_id' => $this->stringValue($this->rowValue($row, 'id'), 'Commercial payout identity'),
            'context_reference' => $this->stringValue($this->rowValue($row, 'context_reference'), 'Payout context'),
            'beneficiary_reference' => $this->stringValue($this->rowValue($row, 'beneficiary_reference'),
                'Payout beneficiary'),
            'method_reference' => $this->stringValue($this->rowValue($row, 'method_reference'), 'Payout method'),
            'amount_minor' => $this->integerValue($this->rowValue($row, 'amount_minor')),
            'currency' => $this->stringValue($this->rowValue($row, 'currency'), 'Payout currency'),
            'idempotency_key' => $this->stringValue($this->rowValue($row, 'idempotency_key'), 'Payout idempotency key'),
            'allocations' => $allocations,
            'state' => $this->stringValue($this->rowValue($row, 'state'), 'Payout state'),
            'revision' => $this->integerValue($this->rowValue($row, 'revision')),
        ];
    }

    private function transition(CanonicalIdentifier $payout, int $expectedRevision,
        CommercialPayoutState $target, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($payout, $expectedRevision, $target, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $row = $this->lockPayout($payout, $expectedRevision);
            $from = CommercialPayoutState::from($this->stringValue($this->rowValue($row, 'state'), 'Payout state'));
            if ($from !== CommercialPayoutState::Pending
                || ! in_array($target, [CommercialPayoutState::Processing, CommercialPayoutState::Cancelled], true)) {
                throw new InvalidArgumentException('Commercial payout transition is unavailable.');
            }
            $next = $expectedRevision + 1;
            $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial payout identity');
            $snapshot = ['payout_id' => $id, 'from_state' => $from->value,
                'to_state' => $target->value, 'revision' => $next];
            $this->authority->verify('commercial_payouts.transition', $actor,
                ['payout_id' => $id, 'state' => $from->value, 'revision' => $expectedRevision], $snapshot, $reason);
            DB::table('commercial_payouts')->where('id', $id)->update([
                'state' => $target->value, 'revision' => $next,
                'actor_reference' => $actor->value, 'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->history($id, $next, $target, $actor, $reason, $snapshot);

            return $next;
        }, 3);
    }

    private function reservedAmount(string $obligationId): int
    {
        return $this->integerValue(DB::table('commercial_payout_allocations as allocations')
            ->join('commercial_payouts as payouts', 'payouts.id', '=', 'allocations.payout_id')
            ->where('allocations.obligation_id', $obligationId)
            ->whereIn('payouts.state', [CommercialPayoutState::Pending->value,
                CommercialPayoutState::Processing->value, CommercialPayoutState::Successful->value])
            ->sum('allocations.amount_minor'));
    }

    private function lockPayout(CanonicalIdentifier $payout, int $expectedRevision): object
    {
        $row = DB::table('commercial_payouts')->where('id', $payout->value)->lockForUpdate()->first();
        if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
            throw new InvalidArgumentException('Commercial payout is unavailable for transition.');
        }

        return $row;
    }

    /** @param array<string,mixed> $snapshot */
    private function history(string $id, int $revision, CommercialPayoutState $state,
        CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        DB::table('commercial_payout_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'payout_id' => $id, 'revision' => $revision,
            'state' => $state->value, 'actor_reference' => $actor->value, 'reason' => $reason,
            'snapshot' => $this->encode($snapshot), 'recorded_at' => now(),
        ]);
    }

    private function lock(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    private function requireReason(string $reason): void
    {
        if (! mb_check_encoding($reason, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial payout reason is unavailable.');
        }
    }

    /** @param array<string,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial payout snapshot is unavailable.', previous: $exception);
        }
    }

    private function rowValue(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }
}
