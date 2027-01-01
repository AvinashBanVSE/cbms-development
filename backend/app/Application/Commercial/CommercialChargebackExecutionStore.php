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

/** Persists a distinct chargeback lifecycle and never contacts a live provider. */
final readonly class CommercialChargebackExecutionStore
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CommercialExecutionOutcomeEvidenceVerifier $outcomeVerifier = new FailClosedCommercialExecutionOutcomeEvidenceVerifier,
    ) {}

    public function initiate(
        CommercialChargebackExecutionDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->lock('commercial-chargeback:'.$definition->contextReference.':'.$definition->idempotencyKey);
            $existing = DB::table('commercial_chargeback_executions')
                ->where('context_reference', $definition->contextReference)
                ->where('idempotency_key', $definition->idempotencyKey)->first();
            if ($existing !== null) {
                if ($this->stringValue($this->rowValue($existing, 'payment_attempt_id'), 'Commercial chargeback payment')
                        !== $definition->paymentAttempt->value
                    || $this->integerValue($this->rowValue($existing, 'amount_minor')) !== $definition->amountMinor
                    || $this->stringValue($this->rowValue($existing, 'currency'), 'Commercial chargeback currency')
                        !== $definition->currency) {
                    throw new InvalidArgumentException('Commercial chargeback idempotency key conflicts.');
                }

                $chargeback = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial chargeback execution identity'));
                $this->authority->verify('commercial_chargeback_executions.initiate', $actor, [], [
                    'chargeback_id' => $chargeback->value,
                    'payment_attempt_id' => $definition->paymentAttempt->value,
                    'context_reference' => $definition->contextReference,
                    'amount_minor' => $definition->amountMinor,
                    'currency' => $definition->currency,
                    'idempotency_key' => $definition->idempotencyKey,
                    'state' => $this->stringValue($this->rowValue($existing, 'state'), 'Commercial chargeback state'),
                    'revision' => $this->integerValue($this->rowValue($existing, 'revision')),
                ], $reason);

                return $chargeback;
            }
            $payment = DB::table('commercial_payment_attempts')->where('id', $definition->paymentAttempt->value)
                ->lockForUpdate()->first();
            if ($payment === null
                || $this->stringValue($this->rowValue($payment, 'context_reference'), 'Commercial chargeback context')
                    !== $definition->contextReference
                || $this->stringValue($this->rowValue($payment, 'state'), 'Commercial chargeback payment state')
                    !== CommercialPaymentAttemptState::Successful->value
                || $this->stringValue($this->rowValue($payment, 'currency'), 'Commercial chargeback currency')
                    !== $definition->currency) {
                throw new InvalidArgumentException('Commercial chargeback payment is unavailable.');
            }
            $reserved = CommercialPaymentReservations::reservedAmount($definition->paymentAttempt);
            $paymentAmount = $this->integerValue($this->rowValue($payment, 'amount_minor'));
            if ($definition->amountMinor > $paymentAmount
                || $definition->amountMinor > PHP_INT_MAX - $reserved
                || $reserved + $definition->amountMinor > $paymentAmount) {
                throw new InvalidArgumentException('Commercial chargeback amount exceeds the available balance.');
            }

            $id = CanonicalIdentifier::generate();
            $snapshot = ['chargeback_id' => $id->value, 'payment_attempt_id' => $definition->paymentAttempt->value,
                'context_reference' => $definition->contextReference, 'amount_minor' => $definition->amountMinor,
                'currency' => $definition->currency, 'idempotency_key' => $definition->idempotencyKey,
                'state' => CommercialChargebackExecutionState::Pending->value];
            $this->authority->verify('commercial_chargeback_executions.initiate', $actor, [], $snapshot, $reason);
            DB::table('commercial_chargeback_executions')->insert([
                'id' => $id->value, 'context_reference' => $definition->contextReference,
                'payment_attempt_id' => $definition->paymentAttempt->value, 'amount_minor' => $definition->amountMinor,
                'currency' => $definition->currency, 'idempotency_key' => $definition->idempotencyKey,
                'state' => CommercialChargebackExecutionState::Pending->value, 'revision' => 1,
                'snapshot' => $this->encode($snapshot), 'actor_reference' => $actor->value, 'reason' => $reason,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->history($id->value, 1, CommercialChargebackExecutionState::Pending, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function process(CanonicalIdentifier $chargeback, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return $this->transition($chargeback, $expectedRevision, CommercialChargebackExecutionState::Processing,
            $actor, $reason);
    }

    public function executionBinding(CanonicalIdentifier $chargeback): CommercialExecutionOutcomeBinding
    {
        $row = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial chargeback execution is unavailable.');
        }

        return $this->outcomeBinding($row);
    }

    /** Recheck current authority before a read-only provider inquiry on an uncertain chargeback. */
    public function authorizeOutcomeInquiry(CanonicalIdentifier $chargeback, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): void
    {
        $this->requireReason($reason);
        DB::transaction(function () use ($chargeback, $expectedRevision, $actor, $reason): void {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)
                ->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Commercial chargeback reconciliation is unavailable.');
            }
            $binding = $this->outcomeBinding($row);
            if ($binding->state !== CommercialChargebackExecutionState::Processing->value
                || $binding->revision !== $expectedRevision) {
                throw new InvalidArgumentException('Commercial chargeback reconciliation binding is unavailable.');
            }
            $snapshot = $binding->toArray();
            $this->authority->verify('commercial_chargeback_executions.outcome', $actor,
                $snapshot, $snapshot, $reason);
        }, 3);
    }

    public function cancel(CanonicalIdentifier $chargeback, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return $this->transition($chargeback, $expectedRevision, CommercialChargebackExecutionState::Cancelled,
            $actor, $reason);
    }

    public function recordOutcome(CanonicalIdentifier $chargeback, int $expectedRevision,
        CommercialChargebackExecutionOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);
        $observed = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)->first();
        if ($observed === null) {
            throw new InvalidArgumentException('Commercial chargeback outcome is unavailable.');
        }
        if ($this->isExactRecordedOutcome($observed, $expectedRevision, $evidence)) {
            return $this->replayRecordedOutcome($chargeback, $expectedRevision, $evidence, $actor, $reason);
        }
        $binding = $this->outcomeBinding($observed);
        if (! in_array($binding->state, [CommercialChargebackExecutionState::Pending->value,
            CommercialChargebackExecutionState::Processing->value], true)
            || $binding->revision !== $expectedRevision
            || $binding->amountMinor !== $evidence->amountMinor
            || $binding->currency !== $evidence->currency) {
            throw new InvalidArgumentException('Commercial chargeback outcome is unavailable.');
        }
        $this->outcomeVerifier->verify($binding, $evidence->outcome->value, $evidence->providerReference,
            $evidence->amountMinor, $evidence->currency, $evidence->evidenceReference);

        $write = function () use ($chargeback, $expectedRevision, $evidence, $actor, $reason, $binding): int {
            return DB::transaction(function () use ($chargeback, $expectedRevision, $evidence, $actor, $reason, $binding): int {
                SecurityChangeFence::acquire();
                $row = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)
                    ->lockForUpdate()->first();
                if ($row === null) {
                    throw new InvalidArgumentException('Commercial chargeback execution is unavailable for transition.');
                }
                if ($this->isExactRecordedOutcome($row, $expectedRevision, $evidence)) {
                    return $this->authorizeRecordedOutcomeReplay($row, $expectedRevision, $evidence, $actor, $reason);
                }
                if ($this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
                    throw new InvalidArgumentException('Commercial chargeback execution is unavailable for transition.');
                }
                if ($this->outcomeBinding($row)->toArray() !== $binding->toArray()) {
                    throw new InvalidArgumentException('Commercial chargeback outcome is unavailable.');
                }
                $state = CommercialChargebackExecutionState::from($this->stringValue($this->rowValue($row, 'state'),
                    'Commercial chargeback state'));
                if (! in_array($state, [CommercialChargebackExecutionState::Pending,
                    CommercialChargebackExecutionState::Processing], true)
                    || $this->integerValue($this->rowValue($row, 'amount_minor')) !== $evidence->amountMinor
                    || $this->stringValue($this->rowValue($row, 'currency'), 'Commercial chargeback currency')
                        !== $evidence->currency) {
                    throw new InvalidArgumentException('Commercial chargeback outcome is unavailable.');
                }
                $context = $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial chargeback context');
                $method = $binding->methodReference;
                $this->lock('commercial-chargeback-execution:'.$context.':'.$method.':'.$evidence->providerReference);
                if (DB::table('commercial_chargeback_executions')
                    ->where('context_reference', $context)
                    ->whereIn('payment_attempt_id', DB::table('commercial_payment_attempts')
                        ->select('id')->where('context_reference', $context)->where('method_reference', $method))
                    ->where('outcome_provider_reference', $evidence->providerReference)->exists()) {
                    throw new InvalidArgumentException('Commercial chargeback execution is already recorded.');
                }
                $next = $expectedRevision + 1;
                $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial chargeback execution identity');
                $snapshot = ['chargeback_id' => $id, 'provider_reference' => $evidence->providerReference,
                    'evidence_reference' => $evidence->evidenceReference, 'outcome' => $evidence->outcome->value,
                    'revision' => $next];
                $this->authority->verify('commercial_chargeback_executions.outcome', $actor,
                    ['chargeback_id' => $id, 'state' => $state->value, 'revision' => $expectedRevision],
                    $snapshot, $reason);
                DB::table('commercial_chargeback_executions')->where('id', $id)->update([
                    'state' => $evidence->outcome->value, 'revision' => $next,
                    'outcome_provider_reference' => $evidence->providerReference,
                    'outcome_evidence_reference' => $evidence->evidenceReference,
                    'actor_reference' => $actor->value, 'reason' => $reason, 'updated_at' => now(),
                ]);
                $this->history($id, $next, $evidence->outcome, $actor, $reason, $snapshot);
                if ($evidence->outcome === CommercialChargebackExecutionState::Successful) {
                    (new CommercialPaymentReversalFinalizer($this->authority))->afterSuccessfulChargeback(
                        CanonicalIdentifier::fromString($this->stringValue($this->rowValue($row, 'payment_attempt_id'),
                            'Commercial chargeback payment identity')),
                        $actor,
                        $reason,
                    );
                }

                return $next;
            }, 3);
        };

        if ($evidence->outcome !== CommercialChargebackExecutionState::Successful) {
            return $write();
        }

        $execution = app(ExecutionTransaction::class);
        $revision = $execution->execute(
            'commercial',
            'commercial.chargeback.outcome',
            'chargeback:'.$chargeback->value,
            'revision:'.$expectedRevision,
            hash('sha256', json_encode([
                $chargeback->value, $expectedRevision, $evidence->outcome->value, $evidence->providerReference,
                $evidence->amountMinor, $evidence->currency, $evidence->evidenceReference,
            ], JSON_THROW_ON_ERROR)),
            $actor->value,
            function (string $executionAttempt) use ($chargeback, $write, $execution): string {
                $revision = $write();
                $record = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)
                    ->sharedLock()->first();
                if ($record === null) {
                    throw new InvalidArgumentException('Successful commercial chargeback is unavailable for event capture.');
                }
                $payment = DB::table('commercial_payments')->where('payment_attempt_id', $record->payment_attempt_id)
                    ->sharedLock()->first();
                if ($payment === null) {
                    throw new InvalidArgumentException('Successful commercial chargeback payment is unavailable.');
                }
                $paymentId = $this->stringValue($this->rowValue($payment, 'id'),
                    'Commercial chargeback payment identity');
                if ($this->stringValue($this->rowValue($payment, 'state'), 'Commercial chargeback payment state')
                    === CommercialPaymentAttemptState::ReversedRefunded->value) {
                    $execution->recordEvent($executionAttempt, CommercialEventContracts::PAYMENT_REVERSED,
                        'commercial', [
                            'payment_id' => $paymentId,
                            'execution_id' => $chargeback->value,
                            'execution_kind' => 'chargeback',
                        ]);
                }
                $execution->recordEvent($executionAttempt, CommercialEventContracts::CHARGEBACK_SUCCESSFUL,
                    'commercial', [
                        'chargeback_execution_id' => $chargeback->value,
                        'payment_id' => $paymentId,
                    ]);

                return (string) $revision;
            },
            onCommittedReplay: function () use ($chargeback, $expectedRevision, $evidence, $actor, $reason): void {
                $this->replayRecordedOutcome($chargeback, $expectedRevision, $evidence, $actor, $reason);
            },
        );

        return (int) $revision;
    }

    private function isExactRecordedOutcome(object $row, int $expectedRevision,
        CommercialChargebackExecutionOutcomeEvidence $evidence): bool
    {
        return (new CommercialExecutionOutcomeReplayGuard)->matches(
            $row, 'commercial_chargeback_execution_history', 'chargeback_execution_id', 'chargeback_id',
            $expectedRevision,
            $evidence->outcome->value, $evidence->providerReference, $evidence->amountMinor,
            $evidence->currency, $evidence->evidenceReference,
        );
    }

    private function replayRecordedOutcome(CanonicalIdentifier $chargeback, int $expectedRevision,
        CommercialChargebackExecutionOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        return DB::transaction(function () use ($chargeback, $expectedRevision, $evidence, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)
                ->lockForUpdate()->first();
            if ($row === null || ! $this->isExactRecordedOutcome($row, $expectedRevision, $evidence)) {
                throw new InvalidArgumentException('Commercial chargeback outcome replay conflicts.');
            }
            if ($evidence->outcome === CommercialChargebackExecutionState::Successful) {
                $this->assertChargebackSuccessEvent($chargeback);
            }

            return $this->authorizeRecordedOutcomeReplay($row, $expectedRevision, $evidence, $actor, $reason);
        }, 3);
    }

    private function assertChargebackSuccessEvent(CanonicalIdentifier $chargeback): void
    {
        $record = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)->first();
        if ($record === null) {
            throw new InvalidArgumentException('Successful commercial chargeback is unavailable.');
        }
        $payment = DB::table('commercial_payments')->where('payment_attempt_id', $record->payment_attempt_id)->first();
        if ($payment === null) {
            throw new InvalidArgumentException('Successful commercial chargeback payment is unavailable.');
        }
        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::CHARGEBACK_SUCCESSFUL)
            ->whereRaw("payload->>'chargeback_execution_id' = ?", [$chargeback->value])->get(['payload']);
        if ($events->count() > 1) {
            throw new InvalidArgumentException('Successful commercial chargeback event is ambiguous.');
        }
        $event = $events->first();
        if ($event === null) {
            throw new InvalidArgumentException('Successful commercial chargeback event is unavailable.');
        }
        $payload = json_decode($this->stringValue($event->payload,
            'Successful commercial chargeback event payload'), true, 512, JSON_THROW_ON_ERROR);
        if ($payload !== [
            'chargeback_execution_id' => $chargeback->value,
            'payment_id' => $this->stringValue($this->rowValue($payment, 'id'),
                'Commercial chargeback payment identity'),
        ]) {
            throw new InvalidArgumentException('Successful commercial chargeback event conflicts.');
        }
        $this->assertPaymentReversedEvent(
            $this->stringValue($this->rowValue($payment, 'id'), 'Commercial chargeback payment identity'),
            $chargeback,
        );
    }

    private function assertPaymentReversedEvent(string $paymentId, CanonicalIdentifier $chargeback): void
    {
        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$chargeback->value])->get(['payload']);
        if ($events->count() > 1) {
            throw new InvalidArgumentException('Commercial payment reversal event is ambiguous.');
        }
        $event = $events->first();
        if ($event === null) {
            throw new InvalidArgumentException('Commercial payment reversal event is unavailable.');
        }
        $payload = json_decode($this->stringValue($event->payload,
            'Commercial payment reversal event payload'), true, 512, JSON_THROW_ON_ERROR);
        if ($payload !== [
            'payment_id' => $paymentId,
            'execution_id' => $chargeback->value,
            'execution_kind' => 'chargeback',
        ]) {
            throw new InvalidArgumentException('Commercial payment reversal event conflicts.');
        }
    }

    private function authorizeRecordedOutcomeReplay(object $row, int $expectedRevision,
        CommercialChargebackExecutionOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial chargeback execution identity');
        $revision = $expectedRevision + 1;
        $snapshot = ['chargeback_id' => $id, 'provider_reference' => $evidence->providerReference,
            'evidence_reference' => $evidence->evidenceReference, 'outcome' => $evidence->outcome->value,
            'revision' => $revision, 'replay' => true];
        $this->authority->verify('commercial_chargeback_executions.outcome', $actor,
            ['chargeback_id' => $id, 'state' => $evidence->outcome->value, 'revision' => $revision],
            $snapshot, $reason);

        return $revision;
    }

    private function outcomeBinding(object $row): CommercialExecutionOutcomeBinding
    {
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial chargeback execution identity');
        $context = $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial chargeback context');
        $paymentId = $this->stringValue($this->rowValue($row, 'payment_attempt_id'),
            'Commercial chargeback payment');
        $payment = DB::table('commercial_payment_attempts')->where('id', $paymentId)
            ->where('context_reference', $context)->first();
        if ($payment === null) {
            throw new InvalidArgumentException('Commercial chargeback outcome is unavailable.');
        }

        return new CommercialExecutionOutcomeBinding(
            'chargeback', $id, $context, $paymentId,
            $this->stringValue($this->rowValue($payment, 'method_reference'), 'Commercial chargeback method'),
            $this->integerValue($this->rowValue($row, 'amount_minor')),
            $this->stringValue($this->rowValue($row, 'currency'), 'Commercial chargeback currency'),
            $this->stringValue($this->rowValue($row, 'state'), 'Commercial chargeback state'),
            $this->integerValue($this->rowValue($row, 'revision')),
        );
    }

    /** @return array<string,mixed> */
    public function snapshot(CanonicalIdentifier $chargeback): array
    {
        $row = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial chargeback execution is unavailable.');
        }

        return [
            'chargeback_id' => $this->stringValue($this->rowValue($row, 'id'), 'Commercial chargeback identity'),
            'payment_attempt_id' => $this->stringValue($this->rowValue($row, 'payment_attempt_id'),
                'Commercial chargeback payment'),
            'amount_minor' => $this->integerValue($this->rowValue($row, 'amount_minor')),
            'currency' => $this->stringValue($this->rowValue($row, 'currency'), 'Commercial chargeback currency'),
            'state' => $this->stringValue($this->rowValue($row, 'state'), 'Commercial chargeback state'),
            'revision' => $this->integerValue($this->rowValue($row, 'revision')),
        ];
    }

    private function transition(CanonicalIdentifier $chargeback, int $expectedRevision,
        CommercialChargebackExecutionState $target, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($chargeback, $expectedRevision, $target, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $row = $this->lockChargeback($chargeback, $expectedRevision);
            $from = CommercialChargebackExecutionState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial chargeback state'));
            if ($from !== CommercialChargebackExecutionState::Pending
                || ! in_array($target, [CommercialChargebackExecutionState::Processing,
                    CommercialChargebackExecutionState::Cancelled], true)) {
                throw new InvalidArgumentException('Commercial chargeback transition is unavailable.');
            }
            $next = $expectedRevision + 1;
            $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial chargeback execution identity');
            $snapshot = ['chargeback_id' => $id, 'from_state' => $from->value, 'to_state' => $target->value,
                'revision' => $next];
            $this->authority->verify('commercial_chargeback_executions.transition', $actor,
                ['chargeback_id' => $id, 'state' => $from->value, 'revision' => $expectedRevision], $snapshot, $reason);
            DB::table('commercial_chargeback_executions')->where('id', $id)->update([
                'state' => $target->value, 'revision' => $next, 'actor_reference' => $actor->value,
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->history($id, $next, $target, $actor, $reason, $snapshot);

            return $next;
        }, 3);
    }

    private function lockChargeback(CanonicalIdentifier $chargeback, int $expectedRevision): object
    {
        $row = DB::table('commercial_chargeback_executions')->where('id', $chargeback->value)
            ->lockForUpdate()->first();
        if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
            throw new InvalidArgumentException('Commercial chargeback execution is unavailable for transition.');
        }

        return $row;
    }

    /** @param array<string,mixed> $snapshot */
    private function history(string $id, int $revision, CommercialChargebackExecutionState $state,
        CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        DB::table('commercial_chargeback_execution_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'chargeback_execution_id' => $id,
            'revision' => $revision, 'state' => $state->value, 'actor_reference' => $actor->value,
            'reason' => $reason, 'snapshot' => $this->encode($snapshot), 'recorded_at' => now(),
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
            throw new InvalidArgumentException('Commercial chargeback reason is unavailable.');
        }
    }

    /** @param array<string,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial chargeback snapshot is unavailable.', previous: $exception);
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
