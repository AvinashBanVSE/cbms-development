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

/** Persists an evidence-bound refund execution without contacting a live provider. */
final readonly class CommercialRefundExecutionStore
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CommercialExecutionOutcomeEvidenceVerifier $outcomeVerifier = new FailClosedCommercialExecutionOutcomeEvidenceVerifier,
    ) {}

    public function initiate(
        CommercialRefundExecutionDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->lock('commercial-refund:'.$definition->contextReference.':'.$definition->idempotencyKey);
            $existing = DB::table('commercial_refund_executions')
                ->where('context_reference', $definition->contextReference)
                ->where('idempotency_key', $definition->idempotencyKey)->first();
            if ($existing !== null) {
                if ($this->stringValue($this->rowValue($existing, 'payment_attempt_id'), 'Commercial refund payment')
                        !== $definition->paymentAttempt->value
                    || $this->integerValue($this->rowValue($existing, 'amount_minor')) !== $definition->amountMinor
                    || $this->stringValue($this->rowValue($existing, 'currency'), 'Commercial refund currency')
                        !== $definition->currency) {
                    throw new InvalidArgumentException('Commercial refund idempotency key conflicts.');
                }

                $refund = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial refund execution identity'));
                $this->authority->verify('commercial_refund_executions.initiate', $actor, [], [
                    'refund_id' => $refund->value,
                    'payment_attempt_id' => $definition->paymentAttempt->value,
                    'context_reference' => $definition->contextReference,
                    'amount_minor' => $definition->amountMinor,
                    'currency' => $definition->currency,
                    'idempotency_key' => $definition->idempotencyKey,
                    'state' => $this->stringValue($this->rowValue($existing, 'state'), 'Commercial refund state'),
                    'revision' => $this->integerValue($this->rowValue($existing, 'revision')),
                ], $reason);

                return $refund;
            }
            $payment = DB::table('commercial_payment_attempts')->where('id', $definition->paymentAttempt->value)
                ->lockForUpdate()->first();
            if ($payment === null
                || $this->stringValue($this->rowValue($payment, 'context_reference'), 'Commercial refund context')
                    !== $definition->contextReference
                || $this->stringValue($this->rowValue($payment, 'state'), 'Commercial refund payment state')
                    !== CommercialPaymentAttemptState::Successful->value
                || $this->stringValue($this->rowValue($payment, 'currency'), 'Commercial refund currency')
                    !== $definition->currency) {
                throw new InvalidArgumentException('Commercial refund payment is unavailable.');
            }
            $reserved = CommercialPaymentReservations::reservedAmount($definition->paymentAttempt);
            $paymentAmount = $this->integerValue($this->rowValue($payment, 'amount_minor'));
            if ($definition->amountMinor > $paymentAmount
                || $definition->amountMinor > PHP_INT_MAX - $reserved
                || $reserved + $definition->amountMinor > $paymentAmount) {
                throw new InvalidArgumentException('Commercial refund amount exceeds the refundable balance.');
            }

            $id = CanonicalIdentifier::generate();
            $snapshot = ['refund_id' => $id->value, 'payment_attempt_id' => $definition->paymentAttempt->value,
                'context_reference' => $definition->contextReference, 'amount_minor' => $definition->amountMinor,
                'currency' => $definition->currency, 'idempotency_key' => $definition->idempotencyKey,
                'state' => CommercialRefundExecutionState::Pending->value];
            $this->authority->verify('commercial_refund_executions.initiate', $actor, [], $snapshot, $reason);
            DB::table('commercial_refund_executions')->insert([
                'id' => $id->value, 'context_reference' => $definition->contextReference,
                'payment_attempt_id' => $definition->paymentAttempt->value, 'amount_minor' => $definition->amountMinor,
                'currency' => $definition->currency, 'idempotency_key' => $definition->idempotencyKey,
                'state' => CommercialRefundExecutionState::Pending->value, 'revision' => 1,
                'snapshot' => $this->encode($snapshot), 'actor_reference' => $actor->value, 'reason' => $reason,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->history($id->value, 1, CommercialRefundExecutionState::Pending, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function process(CanonicalIdentifier $refund, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return $this->transition($refund, $expectedRevision, CommercialRefundExecutionState::Processing, $actor, $reason);
    }

    public function executionBinding(CanonicalIdentifier $refund): CommercialExecutionOutcomeBinding
    {
        $row = DB::table('commercial_refund_executions')->where('id', $refund->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial refund execution is unavailable.');
        }

        return $this->outcomeBinding($row);
    }

    /** Recheck current authority before a read-only provider inquiry on an uncertain execution. */
    public function authorizeOutcomeInquiry(CanonicalIdentifier $refund, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): void
    {
        $this->requireReason($reason);
        DB::transaction(function () use ($refund, $expectedRevision, $actor, $reason): void {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_refund_executions')->where('id', $refund->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Commercial refund reconciliation is unavailable.');
            }
            $binding = $this->outcomeBinding($row);
            if ($binding->state !== CommercialRefundExecutionState::Processing->value
                || $binding->revision !== $expectedRevision) {
                throw new InvalidArgumentException('Commercial refund reconciliation binding is unavailable.');
            }
            $snapshot = $binding->toArray();
            $this->authority->verify('commercial_refund_executions.outcome', $actor,
                $snapshot, $snapshot, $reason);
        }, 3);
    }

    public function cancel(CanonicalIdentifier $refund, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return $this->transition($refund, $expectedRevision, CommercialRefundExecutionState::Cancelled, $actor, $reason);
    }

    public function recordOutcome(CanonicalIdentifier $refund, int $expectedRevision,
        CommercialRefundExecutionOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);
        $observed = DB::table('commercial_refund_executions')->where('id', $refund->value)->first();
        if ($observed === null) {
            throw new InvalidArgumentException('Commercial refund outcome is unavailable.');
        }
        if ($this->isExactRecordedOutcome($observed, $expectedRevision, $evidence)) {
            return $this->replayRecordedOutcome($refund, $expectedRevision, $evidence, $actor, $reason);
        }
        $binding = $this->outcomeBinding($observed);
        if (! in_array($binding->state, [CommercialRefundExecutionState::Pending->value,
            CommercialRefundExecutionState::Processing->value], true)
            || $binding->revision !== $expectedRevision
            || $binding->amountMinor !== $evidence->amountMinor
            || $binding->currency !== $evidence->currency) {
            throw new InvalidArgumentException('Commercial refund outcome is unavailable.');
        }
        $this->outcomeVerifier->verify($binding, $evidence->outcome->value, $evidence->providerReference,
            $evidence->amountMinor, $evidence->currency, $evidence->evidenceReference);

        $write = function () use ($refund, $expectedRevision, $evidence, $actor, $reason, $binding): int {
            return DB::transaction(function () use ($refund, $expectedRevision, $evidence, $actor, $reason, $binding): int {
                SecurityChangeFence::acquire();
                $row = DB::table('commercial_refund_executions')->where('id', $refund->value)
                    ->lockForUpdate()->first();
                if ($row === null) {
                    throw new InvalidArgumentException('Commercial refund execution is unavailable for transition.');
                }
                if ($this->isExactRecordedOutcome($row, $expectedRevision, $evidence)) {
                    return $this->authorizeRecordedOutcomeReplay($row, $expectedRevision, $evidence, $actor, $reason);
                }
                if ($this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
                    throw new InvalidArgumentException('Commercial refund execution is unavailable for transition.');
                }
                if ($this->outcomeBinding($row)->toArray() !== $binding->toArray()) {
                    throw new InvalidArgumentException('Commercial refund outcome is unavailable.');
                }
                $state = CommercialRefundExecutionState::from($this->stringValue($this->rowValue($row, 'state'),
                    'Commercial refund state'));
                if (! in_array($state, [CommercialRefundExecutionState::Pending, CommercialRefundExecutionState::Processing], true)
                    || $this->integerValue($this->rowValue($row, 'amount_minor')) !== $evidence->amountMinor
                    || $this->stringValue($this->rowValue($row, 'currency'), 'Commercial refund currency')
                        !== $evidence->currency) {
                    throw new InvalidArgumentException('Commercial refund outcome is unavailable.');
                }
                $context = $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial refund context');
                $method = $binding->methodReference;
                $this->lock('commercial-refund-execution:'.$context.':'.$method.':'.$evidence->providerReference);
                if (DB::table('commercial_refund_executions')
                    ->where('context_reference', $context)
                    ->whereIn('payment_attempt_id', DB::table('commercial_payment_attempts')
                        ->select('id')->where('context_reference', $context)->where('method_reference', $method))
                    ->where('outcome_provider_reference', $evidence->providerReference)->exists()) {
                    throw new InvalidArgumentException('Commercial refund execution is already recorded.');
                }
                $next = $expectedRevision + 1;
                $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial refund execution identity');
                $outcomeSnapshot = ['refund_id' => $id, 'provider_reference' => $evidence->providerReference,
                    'evidence_reference' => $evidence->evidenceReference, 'outcome' => $evidence->outcome->value,
                    'revision' => $next];
                $this->authority->verify('commercial_refund_executions.outcome', $actor,
                    ['refund_id' => $id, 'state' => $state->value, 'revision' => $expectedRevision],
                    $outcomeSnapshot, $reason);
                DB::table('commercial_refund_executions')->where('id', $id)->update([
                    'state' => $evidence->outcome->value, 'revision' => $next,
                    'outcome_provider_reference' => $evidence->providerReference,
                    'outcome_evidence_reference' => $evidence->evidenceReference,
                    'actor_reference' => $actor->value, 'reason' => $reason, 'updated_at' => now(),
                ]);
                $this->history($id, $next, $evidence->outcome, $actor, $reason, $outcomeSnapshot);
                if ($evidence->outcome === CommercialRefundExecutionState::Successful) {
                    (new CommercialPaymentReversalFinalizer($this->authority))->afterSuccessfulRefund(
                        CanonicalIdentifier::fromString($this->stringValue($this->rowValue($row, 'payment_attempt_id'),
                            'Commercial refund payment identity')),
                        $actor,
                        $reason,
                    );
                }

                return $next;
            }, 3);
        };

        if ($evidence->outcome !== CommercialRefundExecutionState::Successful) {
            return $write();
        }

        $execution = app(ExecutionTransaction::class);
        $revision = $execution->execute(
            'commercial',
            'commercial.refund.outcome',
            'refund:'.$refund->value,
            'revision:'.$expectedRevision,
            hash('sha256', json_encode([
                $refund->value, $expectedRevision, $evidence->outcome->value, $evidence->providerReference,
                $evidence->amountMinor, $evidence->currency, $evidence->evidenceReference,
            ], JSON_THROW_ON_ERROR)),
            $actor->value,
            function (string $executionAttempt) use ($refund, $write, $execution): string {
                $revision = $write();
                $record = DB::table('commercial_refund_executions')->where('id', $refund->value)
                    ->sharedLock()->first();
                if ($record === null) {
                    throw new InvalidArgumentException('Successful commercial refund is unavailable for event capture.');
                }
                $payment = DB::table('commercial_payments')->where('payment_attempt_id', $record->payment_attempt_id)
                    ->sharedLock()->first();
                if ($payment === null) {
                    throw new InvalidArgumentException('Successful commercial refund payment is unavailable.');
                }
                $paymentId = $this->stringValue($this->rowValue($payment, 'id'),
                    'Commercial refund payment identity');
                if ($this->stringValue($this->rowValue($payment, 'state'), 'Commercial refund payment state')
                    === CommercialPaymentAttemptState::ReversedRefunded->value) {
                    $execution->recordEvent($executionAttempt, CommercialEventContracts::PAYMENT_REVERSED,
                        'commercial', [
                            'payment_id' => $paymentId,
                            'execution_id' => $refund->value,
                            'execution_kind' => 'refund',
                        ]);
                }
                $execution->recordEvent($executionAttempt, CommercialEventContracts::REFUND_SUCCESSFUL,
                    'commercial', [
                        'refund_execution_id' => $refund->value,
                        'payment_id' => $paymentId,
                    ]);

                return (string) $revision;
            },
            onCommittedReplay: function () use ($refund, $expectedRevision, $evidence, $actor, $reason): void {
                $this->replayRecordedOutcome($refund, $expectedRevision, $evidence, $actor, $reason);
            },
        );

        return (int) $revision;
    }

    private function isExactRecordedOutcome(object $row, int $expectedRevision,
        CommercialRefundExecutionOutcomeEvidence $evidence): bool
    {
        return (new CommercialExecutionOutcomeReplayGuard)->matches(
            $row, 'commercial_refund_execution_history', 'refund_execution_id', 'refund_id', $expectedRevision,
            $evidence->outcome->value, $evidence->providerReference, $evidence->amountMinor,
            $evidence->currency, $evidence->evidenceReference,
        );
    }

    private function replayRecordedOutcome(CanonicalIdentifier $refund, int $expectedRevision,
        CommercialRefundExecutionOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        return DB::transaction(function () use ($refund, $expectedRevision, $evidence, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_refund_executions')->where('id', $refund->value)
                ->lockForUpdate()->first();
            if ($row === null || ! $this->isExactRecordedOutcome($row, $expectedRevision, $evidence)) {
                throw new InvalidArgumentException('Commercial refund outcome replay conflicts.');
            }
            if ($evidence->outcome === CommercialRefundExecutionState::Successful) {
                $this->assertRefundSuccessEvent($refund);
            }

            return $this->authorizeRecordedOutcomeReplay($row, $expectedRevision, $evidence, $actor, $reason);
        }, 3);
    }

    private function assertRefundSuccessEvent(CanonicalIdentifier $refund): void
    {
        $record = DB::table('commercial_refund_executions')->where('id', $refund->value)->first();
        if ($record === null) {
            throw new InvalidArgumentException('Successful commercial refund is unavailable.');
        }
        $payment = DB::table('commercial_payments')->where('payment_attempt_id', $record->payment_attempt_id)->first();
        if ($payment === null) {
            throw new InvalidArgumentException('Successful commercial refund payment is unavailable.');
        }
        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::REFUND_SUCCESSFUL)
            ->whereRaw("payload->>'refund_execution_id' = ?", [$refund->value])->get(['payload']);
        if ($events->count() > 1) {
            throw new InvalidArgumentException('Successful commercial refund event is ambiguous.');
        }
        $event = $events->first();
        if ($event === null) {
            throw new InvalidArgumentException('Successful commercial refund event is unavailable.');
        }
        $payload = json_decode($this->stringValue($event->payload,
            'Successful commercial refund event payload'), true, 512, JSON_THROW_ON_ERROR);
        if ($payload !== [
            'refund_execution_id' => $refund->value,
            'payment_id' => $this->stringValue($this->rowValue($payment, 'id'),
                'Commercial refund payment identity'),
        ]) {
            throw new InvalidArgumentException('Successful commercial refund event conflicts.');
        }
        $this->assertPaymentReversedEvent(
            $this->stringValue($this->rowValue($payment, 'id'), 'Commercial refund payment identity'),
            $refund,
        );
    }

    private function assertPaymentReversedEvent(string $paymentId, CanonicalIdentifier $refund): void
    {
        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$refund->value])->get(['payload']);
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
            'execution_id' => $refund->value,
            'execution_kind' => 'refund',
        ]) {
            throw new InvalidArgumentException('Commercial payment reversal event conflicts.');
        }
    }

    private function authorizeRecordedOutcomeReplay(object $row, int $expectedRevision,
        CommercialRefundExecutionOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial refund execution identity');
        $revision = $expectedRevision + 1;
        $snapshot = ['refund_id' => $id, 'provider_reference' => $evidence->providerReference,
            'evidence_reference' => $evidence->evidenceReference, 'outcome' => $evidence->outcome->value,
            'revision' => $revision, 'replay' => true];
        $this->authority->verify('commercial_refund_executions.outcome', $actor,
            ['refund_id' => $id, 'state' => $evidence->outcome->value, 'revision' => $revision], $snapshot, $reason);

        return $revision;
    }

    private function outcomeBinding(object $row): CommercialExecutionOutcomeBinding
    {
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial refund execution identity');
        $context = $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial refund context');
        $paymentId = $this->stringValue($this->rowValue($row, 'payment_attempt_id'), 'Commercial refund payment');
        $payment = DB::table('commercial_payment_attempts')->where('id', $paymentId)
            ->where('context_reference', $context)->first();
        if ($payment === null) {
            throw new InvalidArgumentException('Commercial refund outcome is unavailable.');
        }

        return new CommercialExecutionOutcomeBinding(
            'refund', $id, $context, $paymentId,
            $this->stringValue($this->rowValue($payment, 'method_reference'), 'Commercial refund method'),
            $this->integerValue($this->rowValue($row, 'amount_minor')),
            $this->stringValue($this->rowValue($row, 'currency'), 'Commercial refund currency'),
            $this->stringValue($this->rowValue($row, 'state'), 'Commercial refund state'),
            $this->integerValue($this->rowValue($row, 'revision')),
        );
    }

    private function transition(CanonicalIdentifier $refund, int $expectedRevision,
        CommercialRefundExecutionState $target, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($refund, $expectedRevision, $target, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $row = $this->lockRefund($refund, $expectedRevision);
            $from = CommercialRefundExecutionState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial refund state'));
            if (($from !== CommercialRefundExecutionState::Pending)
                || ! in_array($target, [CommercialRefundExecutionState::Processing, CommercialRefundExecutionState::Cancelled], true)) {
                throw new InvalidArgumentException('Commercial refund transition is unavailable.');
            }
            $next = $expectedRevision + 1;
            $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial refund execution identity');
            $snapshot = ['refund_id' => $id, 'from_state' => $from->value, 'to_state' => $target->value,
                'revision' => $next];
            $this->authority->verify('commercial_refund_executions.transition', $actor,
                ['refund_id' => $id, 'state' => $from->value, 'revision' => $expectedRevision], $snapshot, $reason);
            DB::table('commercial_refund_executions')->where('id', $id)->update([
                'state' => $target->value, 'revision' => $next, 'actor_reference' => $actor->value,
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->history($id, $next, $target, $actor, $reason, $snapshot);

            return $next;
        }, 3);
    }

    private function lockRefund(CanonicalIdentifier $refund, int $expectedRevision): object
    {
        $row = DB::table('commercial_refund_executions')->where('id', $refund->value)->lockForUpdate()->first();
        if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
            throw new InvalidArgumentException('Commercial refund execution is unavailable for transition.');
        }

        return $row;
    }

    /** @param array<string,mixed> $snapshot */
    private function history(string $id, int $revision, CommercialRefundExecutionState $state,
        CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        DB::table('commercial_refund_execution_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'refund_execution_id' => $id, 'revision' => $revision,
            'state' => $state->value, 'actor_reference' => $actor->value, 'reason' => $reason,
            'snapshot' => $this->encode($snapshot), 'recorded_at' => now(),
        ]);
    }

    /** @param array<string,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial refund snapshot is unavailable.', previous: $exception);
        }
    }

    private function lock(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    private function requireReason(string $reason): void
    {
        if (! mb_check_encoding($reason, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial refund reason is unavailable.');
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
