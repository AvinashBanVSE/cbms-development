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

/** Persists provider-neutral payment attempts and verified outcome evidence. */
final readonly class CommercialPaymentAttemptStore
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CommercialPaymentOutcomeEvidenceVerifier $outcomeVerifier = new FailClosedCommercialPaymentOutcomeEvidenceVerifier,
    ) {}

    public function initiate(
        CommercialPaymentAttemptDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->lock('commercial-payment:'.$definition->contextReference.':'.$definition->idempotencyKey);
            $existing = DB::table('commercial_payment_attempts')
                ->where('context_reference', $definition->contextReference)
                ->where('idempotency_key', $definition->idempotencyKey)->first();
            if ($existing !== null) {
                if ($this->stringValue($this->rowValue($existing, 'invoice_id'), 'Commercial payment invoice')
                        !== $definition->invoice->value
                    || $this->stringValue($this->rowValue($existing, 'method_reference'), 'Commercial payment method')
                        !== $definition->methodReference
                    || $this->integerValue($this->rowValue($existing, 'amount_minor')) !== $definition->amountMinor) {
                    throw new InvalidArgumentException('Commercial payment idempotency key conflicts.');
                }

                $attempt = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial payment attempt identity'));
                $current = $this->snapshot($attempt);
                $this->authority->verify('commercial_payment_attempts.initiate', $actor, [], [
                    'attempt_id' => $attempt->value,
                    'state' => $current['state'],
                    'snapshot' => $this->stringValue($this->rowValue($existing, 'snapshot'),
                        'Commercial payment attempt snapshot'),
                ], $reason);

                return $attempt;
            }
            $invoice = DB::table('commercial_invoices')->where('id', $definition->invoice->value)
                ->lockForUpdate()->first();
            if ($invoice === null
                || $this->stringValue($this->rowValue($invoice, 'context_reference'), 'Commercial invoice context')
                    !== $definition->contextReference
                || ! in_array($this->stringValue($this->rowValue($invoice, 'state'), 'Commercial invoice state'),
                    [CommercialInvoiceState::Open->value, CommercialInvoiceState::PastDue->value,
                        CommercialInvoiceState::PartiallyPaid->value], true)
                || $this->integerValue($this->rowValue($invoice, 'total_minor')) < $definition->amountMinor) {
                throw new InvalidArgumentException('Commercial payment invoice is unavailable.');
            }
            $id = CanonicalIdentifier::generate();
            $snapshot = $this->encode([
                'context_reference' => $definition->contextReference, 'invoice_id' => $definition->invoice->value,
                'method_reference' => $definition->methodReference, 'amount_minor' => $definition->amountMinor,
                'currency' => $definition->currency, 'idempotency_key' => $definition->idempotencyKey,
            ]);
            $this->authority->verify('commercial_payment_attempts.initiate', $actor, [], [
                'attempt_id' => $id->value, 'state' => CommercialPaymentAttemptState::Initiated->value,
                'snapshot' => $snapshot,
            ], $reason);
            DB::table('commercial_payment_attempts')->insert([
                'id' => $id->value, 'context_reference' => $definition->contextReference,
                'invoice_id' => $definition->invoice->value, 'method_reference' => $definition->methodReference,
                'amount_minor' => $definition->amountMinor, 'currency' => $definition->currency,
                'idempotency_key' => $definition->idempotencyKey,
                'state' => CommercialPaymentAttemptState::Initiated->value, 'revision' => 1,
                'snapshot' => $snapshot, 'actor_reference' => $actor->value, 'reason' => $reason,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->history($id->value, 1, CommercialPaymentAttemptState::Initiated, $actor, $reason, $snapshot);

            return $id;
        }, 3);
    }

    public function markProcessing(CanonicalIdentifier $attempt, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return $this->transition($attempt, $expectedRevision, CommercialPaymentAttemptState::Processing, $actor, $reason);
    }

    public function markProcessingForExecution(
        CanonicalIdentifier $attempt,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
        CommercialPaymentExecutionAdmission $admission,
    ): int {
        return DB::transaction(function () use ($attempt, $expectedRevision, $actor, $reason, $admission): int {
            $row = $this->lockAttempt($attempt, $expectedRevision);
            $invoiceId = $this->stringValue($this->rowValue($row, 'invoice_id'), 'Commercial payment invoice');
            $invoice = DB::table('commercial_invoices')->where('id', $invoiceId)->lockForUpdate()->first();
            if ($invoice === null) {
                throw new InvalidArgumentException('Commercial payment invoice is unavailable for execution.');
            }
            $admission->assertEligible($this->outcomeBinding($row));

            return $this->transition($attempt, $expectedRevision, CommercialPaymentAttemptState::Processing,
                $actor, $reason);
        }, 3);
    }

    public function recordOutcome(CanonicalIdentifier $attempt, int $expectedRevision,
        CommercialPaymentOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);
        $observed = DB::table('commercial_payment_attempts')->where('id', $attempt->value)->first();
        if ($observed === null) {
            throw new InvalidArgumentException('Commercial payment outcome is unavailable.');
        }
        if ($this->isExactRecordedOutcome($observed, $expectedRevision, $evidence)) {
            return $this->replayRecordedOutcome($attempt, $expectedRevision, $evidence, $actor, $reason);
        }
        $binding = $this->outcomeBinding($observed);
        if (! in_array($binding->state, [CommercialPaymentAttemptState::Initiated,
            CommercialPaymentAttemptState::Processing], true)
            || $binding->revision !== $expectedRevision
            || $binding->amountMinor !== $evidence->amountMinor
            || $binding->currency !== $evidence->currency) {
            throw new InvalidArgumentException('Commercial payment outcome is unavailable.');
        }
        // Provider or bank evidence verification may perform external I/O. Run
        // it before opening the database transaction; the locked CAS below
        // ensures the evidence still refers to the same attempt revision.
        $this->outcomeVerifier->verify($binding, $evidence);

        $write = function () use ($attempt, $expectedRevision, $evidence, $actor, $reason, $binding): int {
            return DB::transaction(function () use ($attempt, $expectedRevision, $evidence, $actor, $reason, $binding): int {
                SecurityChangeFence::acquire();
                $row = DB::table('commercial_payment_attempts')->where('id', $attempt->value)
                    ->lockForUpdate()->first();
                if ($row === null) {
                    throw new InvalidArgumentException('Commercial payment attempt is unavailable for transition.');
                }
                if ($this->isExactRecordedOutcome($row, $expectedRevision, $evidence)) {
                    if ($evidence->outcome === CommercialPaymentAttemptState::Successful) {
                        $this->assertPaymentSuccessEvent($attempt);
                    }

                    return $this->authorizeRecordedOutcomeReplay($row, $expectedRevision, $evidence, $actor, $reason);
                }
                if ($this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
                    throw new InvalidArgumentException('Commercial payment attempt is unavailable for transition.');
                }
                if ($this->outcomeBinding($row)->toArray() !== $binding->toArray()) {
                    throw new InvalidArgumentException('Commercial payment outcome is unavailable.');
                }
                $state = $binding->state;
                $method = $this->rowValue($row, 'method_reference');
                $context = $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial payment context');
                if (! is_string($method) || $method === '') {
                    throw new InvalidArgumentException('Commercial payment execution is already recorded.');
                }
                $this->lock('commercial-payment-execution:'.$context.':'.$method.':'.$evidence->providerReference);
                if (DB::table('commercial_payment_attempts')->where('context_reference', $context)
                    ->where('method_reference', $method)
                    ->where('outcome_provider_reference', $evidence->providerReference)->exists()) {
                    throw new InvalidArgumentException('Commercial payment execution is already recorded.');
                }
                $next = $expectedRevision + 1;
                $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial payment attempt identity');
                $paymentId = $evidence->outcome === CommercialPaymentAttemptState::Successful
                    ? CanonicalIdentifier::generate() : null;
                $outcomeSnapshot = ['attempt_id' => $id, 'provider_reference' => $evidence->providerReference,
                    'evidence_reference' => $evidence->evidenceReference, 'outcome' => $evidence->outcome->value,
                    'revision' => $next];
                if ($paymentId !== null) {
                    $invoice = DB::table('commercial_invoices')->where('id', $row->invoice_id)->sharedLock()->first();
                    if ($invoice === null || $invoice->context_reference !== $context
                        || $invoice->currency !== $evidence->currency) {
                        throw new InvalidArgumentException('Successful commercial payment invoice binding is unavailable.');
                    }
                    $paymentSnapshot = ['payment_id' => $paymentId->value, 'attempt_id' => $id,
                        'invoice_id' => $row->invoice_id, 'context_reference' => $context,
                        'commercial_account_reference' => $invoice->commercial_account_reference,
                        'method_reference' => $method, 'amount_minor' => $evidence->amountMinor,
                        'currency' => $evidence->currency, 'provider_reference' => $evidence->providerReference,
                        'evidence_reference' => $evidence->evidenceReference];
                    $outcomeSnapshot['payment'] = $paymentSnapshot;
                }
                SecurityChangeFence::acquire();
                $this->authority->verify('commercial_payment_attempts.outcome', $actor,
                    ['attempt_id' => $id, 'state' => $state->value, 'revision' => $expectedRevision],
                    $outcomeSnapshot, $reason);
                DB::table('commercial_payment_attempts')->where('id', $id)->update([
                    'state' => $evidence->outcome->value, 'revision' => $next,
                    'outcome_provider_reference' => $evidence->providerReference,
                    'outcome_evidence_reference' => $evidence->evidenceReference,
                    'actor_reference' => $actor->value, 'reason' => $reason, 'updated_at' => now(),
                ]);
                $this->history($id, $next, $evidence->outcome, $actor, $reason, $outcomeSnapshot);
                if ($paymentId !== null) {
                    DB::table('commercial_payments')->insert([
                        'id' => $paymentId->value,
                        'payment_attempt_id' => $id,
                        'context_reference' => $context,
                        'commercial_account_reference' => $invoice->commercial_account_reference,
                        'invoice_id' => $row->invoice_id,
                        'method_reference' => $method,
                        'amount_minor' => $evidence->amountMinor,
                        'currency' => $evidence->currency,
                        'provider_reference' => $evidence->providerReference,
                        'evidence_reference' => $evidence->evidenceReference,
                        'actor_reference' => $actor->value,
                        'reason' => $reason,
                        'created_at' => now(),
                    ]);
                    $paymentHistory = $paymentSnapshot + ['event' => 'successful_payment', 'revision' => 1];
                    DB::table('commercial_payment_history')->insert([
                        'id' => CanonicalIdentifier::generate()->value,
                        'payment_id' => $paymentId->value,
                        'revision' => 1,
                        'state' => 'successful',
                        'actor_reference' => $actor->value,
                        'reason' => $reason,
                        'snapshot' => json_encode($paymentHistory, JSON_THROW_ON_ERROR
                            | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        'recorded_at' => now(),
                    ]);
                }

                return $next;
            }, 3);
        };

        if ($evidence->outcome !== CommercialPaymentAttemptState::Successful) {
            return $write();
        }

        $execution = app(ExecutionTransaction::class);
        $revision = $execution->execute(
            'commercial',
            'commercial.payment.outcome',
            'payment-attempt:'.$attempt->value,
            'revision:'.$expectedRevision,
            hash('sha256', json_encode([
                $attempt->value, $expectedRevision, $evidence->outcome->value, $evidence->providerReference,
                $evidence->amountMinor, $evidence->currency, $evidence->evidenceReference,
            ], JSON_THROW_ON_ERROR)),
            $actor->value,
            function (string $executionAttempt) use ($attempt, $write, $execution): string {
                $revision = $write();
                $payment = DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)
                    ->sharedLock()->first();
                if ($payment === null) {
                    throw new InvalidArgumentException('Successful commercial payment is unavailable for event capture.');
                }
                $execution->recordEvent($executionAttempt, CommercialEventContracts::PAYMENT_SUCCESSFUL,
                    'commercial', [
                        'payment_id' => $this->stringValue($this->rowValue($payment, 'id'),
                            'Commercial payment identity'),
                        'attempt_id' => $attempt->value,
                        'invoice_id' => $this->stringValue($this->rowValue($payment, 'invoice_id'),
                            'Commercial payment invoice'),
                    ]);

                return (string) $revision;
            },
            onCommittedReplay: function () use ($attempt, $expectedRevision, $evidence, $actor, $reason): void {
                $this->replayRecordedOutcome($attempt, $expectedRevision, $evidence, $actor, $reason);
            },
        );

        return (int) $revision;
    }

    /** Return the committed revision only for the same persisted terminal outcome and evidence. */
    private function replayRecordedOutcome(
        CanonicalIdentifier $attempt,
        int $expectedRevision,
        CommercialPaymentOutcomeEvidence $evidence,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($attempt, $expectedRevision, $evidence, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_payment_attempts')->where('id', $attempt->value)
                ->lockForUpdate()->first();
            if ($row === null || ! $this->isExactRecordedOutcome($row, $expectedRevision, $evidence)) {
                throw new InvalidArgumentException('Commercial payment outcome replay conflicts.');
            }
            if ($evidence->outcome === CommercialPaymentAttemptState::Successful) {
                $this->assertPaymentSuccessEvent($attempt);
            }

            return $this->authorizeRecordedOutcomeReplay($row, $expectedRevision, $evidence, $actor, $reason);
        }, 3);
    }

    private function assertPaymentSuccessEvent(CanonicalIdentifier $attempt): void
    {
        $payment = DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)->first();
        if ($payment === null) {
            throw new InvalidArgumentException('Successful commercial payment is unavailable.');
        }
        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_SUCCESSFUL)
            ->whereRaw("payload->>'attempt_id' = ?", [$attempt->value])->get(['payload']);
        if ($events->count() > 1) {
            throw new InvalidArgumentException('Successful commercial payment event is ambiguous.');
        }
        $event = $events->first();
        if ($event === null) {
            throw new InvalidArgumentException('Successful commercial payment event is unavailable.');
        }
        $payload = json_decode($this->stringValue($event->payload,
            'Successful commercial payment event payload'), true, 512, JSON_THROW_ON_ERROR);
        if ($payload !== [
            'payment_id' => $this->stringValue($this->rowValue($payment, 'id'), 'Commercial payment identity'),
            'attempt_id' => $attempt->value,
            'invoice_id' => $this->stringValue($this->rowValue($payment, 'invoice_id'),
                'Commercial payment invoice'),
        ]) {
            throw new InvalidArgumentException('Successful commercial payment event conflicts.');
        }
    }

    private function authorizeRecordedOutcomeReplay(object $row, int $expectedRevision,
        CommercialPaymentOutcomeEvidence $evidence, CanonicalIdentifier $actor, string $reason): int
    {
        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial payment attempt identity');
        $revision = $expectedRevision + 1;
        $snapshot = [
            'attempt_id' => $id,
            'provider_reference' => $evidence->providerReference,
            'evidence_reference' => $evidence->evidenceReference,
            'outcome' => $evidence->outcome->value,
            'revision' => $revision,
            'replay' => true,
        ];
        $this->authority->verify('commercial_payment_attempts.outcome', $actor,
            ['attempt_id' => $id, 'state' => $evidence->outcome->value, 'revision' => $revision],
            $snapshot, $reason);

        return $revision;
    }

    private function isExactRecordedOutcome(
        object $row,
        int $expectedRevision,
        CommercialPaymentOutcomeEvidence $evidence,
    ): bool {
        $revision = $this->integerValue($this->rowValue($row, 'revision'));
        if ($revision !== $expectedRevision + 1
            || $this->rowValue($row, 'state') !== $evidence->outcome->value
            || $this->rowValue($row, 'outcome_provider_reference') !== $evidence->providerReference
            || $this->rowValue($row, 'outcome_evidence_reference') !== $evidence->evidenceReference
            || $this->integerValue($this->rowValue($row, 'amount_minor')) !== $evidence->amountMinor
            || $this->rowValue($row, 'currency') !== $evidence->currency) {
            return false;
        }

        $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial payment attempt identity');
        $history = DB::table('commercial_payment_attempt_history')->where('attempt_id', $id)
            ->where('revision', $revision)->where('state', $evidence->outcome->value)->first(['snapshot']);
        if ($history === null || ! is_string($history->snapshot)) {
            return false;
        }
        try {
            $snapshot = json_decode($history->snapshot, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        $matches = is_array($snapshot)
            && ($snapshot['attempt_id'] ?? null) === $id
            && ($snapshot['provider_reference'] ?? null) === $evidence->providerReference
            && ($snapshot['evidence_reference'] ?? null) === $evidence->evidenceReference
            && ($snapshot['outcome'] ?? null) === $evidence->outcome->value
            && ($snapshot['revision'] ?? null) === $revision;
        if (! $matches || $evidence->outcome !== CommercialPaymentAttemptState::Successful) {
            return $matches;
        }

        $payment = DB::table('commercial_payments')->where('payment_attempt_id', $id)->first();

        return $payment !== null
            && $payment->invoice_id === $this->rowValue($row, 'invoice_id')
            && $payment->context_reference === $this->rowValue($row, 'context_reference')
            && $payment->method_reference === $this->rowValue($row, 'method_reference')
            && $this->integerValue($payment->amount_minor) === $evidence->amountMinor
            && $payment->currency === $evidence->currency
            && $payment->provider_reference === $evidence->providerReference
            && $payment->evidence_reference === $evidence->evidenceReference;
    }

    /** @return array<string,mixed> */
    public function snapshot(CanonicalIdentifier $attempt): array
    {
        $row = DB::table('commercial_payment_attempts')->where('id', $attempt->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial payment attempt is unavailable.');
        }

        return ['attempt_id' => $this->stringValue($this->rowValue($row, 'id'), 'Commercial payment attempt identity'),
            'invoice_id' => $this->stringValue($this->rowValue($row, 'invoice_id'), 'Commercial payment invoice'),
            'state' => $this->stringValue($this->rowValue($row, 'state'), 'Commercial payment state'),
            'amount_minor' => $this->integerValue($this->rowValue($row, 'amount_minor')),
            'revision' => $this->integerValue($this->rowValue($row, 'revision'))];
    }

    public function executionBinding(CanonicalIdentifier $attempt): CommercialPaymentOutcomeBinding
    {
        $row = DB::table('commercial_payment_attempts')->where('id', $attempt->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial payment attempt is unavailable.');
        }

        return $this->outcomeBinding($row);
    }

    /** Recheck current authority before a read-only provider inquiry on an uncertain attempt. */
    public function authorizeOutcomeInquiry(CanonicalIdentifier $attempt, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): void
    {
        $this->requireReason($reason);
        DB::transaction(function () use ($attempt, $expectedRevision, $actor, $reason): void {
            SecurityChangeFence::acquire();
            $row = DB::table('commercial_payment_attempts')->where('id', $attempt->value)->lockForUpdate()->first();
            if ($row === null) {
                throw new InvalidArgumentException('Commercial payment reconciliation is unavailable.');
            }
            $binding = $this->outcomeBinding($row);
            if ($binding->state !== CommercialPaymentAttemptState::Processing
                || $binding->revision !== $expectedRevision) {
                throw new InvalidArgumentException('Commercial payment reconciliation binding is unavailable.');
            }
            $snapshot = $binding->toArray();
            $this->authority->verify('commercial_payment_attempts.outcome', $actor,
                $snapshot, $snapshot, $reason);
        }, 3);
    }

    private function transition(CanonicalIdentifier $attempt, int $expectedRevision,
        CommercialPaymentAttemptState $target, CanonicalIdentifier $actor, string $reason): int
    {
        $this->requireReason($reason);

        return DB::transaction(function () use ($attempt, $expectedRevision, $target, $actor, $reason): int {
            $row = $this->lockAttempt($attempt, $expectedRevision);
            $from = CommercialPaymentAttemptState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial payment state'));
            if ($from !== CommercialPaymentAttemptState::Initiated || $target !== CommercialPaymentAttemptState::Processing) {
                throw new InvalidArgumentException('Commercial payment transition is unavailable.');
            }
            $next = $expectedRevision + 1;
            $id = $this->stringValue($this->rowValue($row, 'id'), 'Commercial payment attempt identity');
            SecurityChangeFence::acquire();
            $this->authority->verify('commercial_payment_attempts.processing', $actor,
                ['attempt_id' => $id, 'state' => $from->value, 'revision' => $expectedRevision],
                ['attempt_id' => $id, 'state' => $target->value, 'revision' => $next], $reason);
            DB::table('commercial_payment_attempts')->where('id', $id)->update([
                'state' => $target->value, 'revision' => $next, 'actor_reference' => $actor->value,
                'reason' => $reason, 'updated_at' => now(),
            ]);
            $this->history($id, $next, $target, $actor, $reason, ['attempt_id' => $id, 'state' => $target->value]);

            return $next;
        }, 3);
    }

    private function lockAttempt(CanonicalIdentifier $attempt, int $expectedRevision): object
    {
        SecurityChangeFence::acquire();
        $row = DB::table('commercial_payment_attempts')->where('id', $attempt->value)->lockForUpdate()->first();
        if ($row === null || $this->integerValue($this->rowValue($row, 'revision')) !== $expectedRevision) {
            throw new InvalidArgumentException('Commercial payment attempt is unavailable for transition.');
        }

        return $row;
    }

    private function outcomeBinding(object $row): CommercialPaymentOutcomeBinding
    {
        $invoiceReference = $this->stringValue($this->rowValue($row, 'invoice_id'), 'Commercial payment invoice');
        $contextReference = $this->stringValue($this->rowValue($row, 'context_reference'), 'Commercial payment context');
        $invoice = DB::table('commercial_invoices')->where('id', $invoiceReference)->first();
        if ($invoice === null
            || $this->stringValue($this->rowValue($invoice, 'context_reference'), 'Commercial invoice context')
                !== $contextReference) {
            throw new InvalidArgumentException('Commercial payment outcome is unavailable.');
        }

        return new CommercialPaymentOutcomeBinding(
            $this->stringValue($this->rowValue($row, 'id'), 'Commercial payment attempt identity'),
            $contextReference,
            $this->stringValue($this->rowValue($invoice, 'commercial_account_reference'), 'Commercial payment account'),
            $invoiceReference,
            $this->stringValue($this->rowValue($row, 'method_reference'), 'Commercial payment method'),
            $this->integerValue($this->rowValue($row, 'amount_minor')),
            $this->stringValue($this->rowValue($row, 'currency'), 'Commercial payment currency'),
            CommercialPaymentAttemptState::from($this->stringValue($this->rowValue($row, 'state'),
                'Commercial payment state')),
            $this->integerValue($this->rowValue($row, 'revision')),
        );
    }

    private function history(string $id, int $revision, CommercialPaymentAttemptState $state,
        CanonicalIdentifier $actor, string $reason, mixed $snapshot): void
    {
        DB::table('commercial_payment_attempt_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'attempt_id' => $id, 'revision' => $revision,
            'state' => $state->value, 'actor_reference' => $actor->value, 'reason' => $reason,
            'snapshot' => is_string($snapshot) ? $snapshot : (is_array($snapshot)
                ? $this->encode($snapshot) : throw new InvalidArgumentException('Commercial payment snapshot is unavailable.')),
            'recorded_at' => now(),
        ]);
    }

    /** @param array<array-key,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial payment snapshot is unavailable.', previous: $exception);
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
            throw new InvalidArgumentException('Commercial payment reason is unavailable.');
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
