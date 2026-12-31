<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Closes a successful Payment only after linked confirmed reversals equal its gross amount. */
final readonly class CommercialPaymentReversalFinalizer
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function afterSuccessfulRefund(
        CanonicalIdentifier $payment,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $this->completeIfFullyReversed($payment, $actor, $reason, 'commercial_payment_attempts.refund');
    }

    public function afterSuccessfulChargeback(
        CanonicalIdentifier $payment,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $this->completeIfFullyReversed($payment, $actor, $reason, 'commercial_payment_attempts.chargeback');
    }

    private function completeIfFullyReversed(
        CanonicalIdentifier $payment,
        CanonicalIdentifier $actor,
        string $reason,
        string $operation,
    ): void {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Commercial payment reversal requires its execution transaction.');
        }
        SecurityChangeFence::acquire();
        $row = DB::table('commercial_payment_attempts')->where('id', $payment->value)->lockForUpdate()->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial payment is unavailable for reversal.');
        }
        $paymentRow = DB::table('commercial_payments')->where('payment_attempt_id', $payment->value)
            ->lockForUpdate()->first();
        if ($paymentRow === null) {
            throw new InvalidArgumentException('Commercial Payment record is unavailable for reversal.');
        }
        $state = CommercialPaymentAttemptState::from($this->stringValue($row->state, 'Commercial payment state'));
        if ($state === CommercialPaymentAttemptState::ReversedRefunded) {
            if ($paymentRow->state !== CommercialPaymentAttemptState::ReversedRefunded->value
                || $this->integerValue($paymentRow->revision, 'Commercial Payment revision') !== 2) {
                throw new InvalidArgumentException('Commercial Payment reversal state is unavailable.');
            }

            return;
        }
        if ($state !== CommercialPaymentAttemptState::Successful
            || $paymentRow->state !== CommercialPaymentAttemptState::Successful->value
            || $this->integerValue($paymentRow->revision, 'Commercial Payment revision') !== 1) {
            throw new InvalidArgumentException('Commercial payment is unavailable for reversal.');
        }
        $gross = $this->integerValue($row->amount_minor, 'Commercial payment amount');
        $reversals = CommercialPaymentReservations::confirmedReversals($payment);
        $reversed = $reversals['amount_minor'];
        if ($reversed > $gross) {
            throw new InvalidArgumentException('Commercial confirmed reversals exceed the payment amount.');
        }
        if ($reversed !== $gross) {
            return;
        }

        $revision = $this->integerValue($row->revision, 'Commercial payment revision');
        $next = $revision + 1;
        $snapshot = [
            'attempt_id' => $payment->value,
            'payment_id' => $paymentRow->id,
            'from_state' => CommercialPaymentAttemptState::Successful->value,
            'to_state' => CommercialPaymentAttemptState::ReversedRefunded->value,
            'confirmed_reversal_minor' => $reversed,
            'confirmed_reversals' => $reversals['sources'],
            'revision' => $next,
        ];
        $this->authority->verify($operation, $actor, [
            'attempt_id' => $payment->value,
            'state' => CommercialPaymentAttemptState::Successful->value,
            'revision' => $revision,
        ], $snapshot, $reason);
        DB::table('commercial_payment_attempts')->where('id', $payment->value)->update([
            'state' => CommercialPaymentAttemptState::ReversedRefunded->value,
            'revision' => $next,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'updated_at' => now(),
        ]);
        DB::table('commercial_payment_attempt_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'attempt_id' => $payment->value,
            'revision' => $next,
            'state' => CommercialPaymentAttemptState::ReversedRefunded->value,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'recorded_at' => now(),
        ]);
        $paymentRevision = $this->integerValue($paymentRow->revision, 'Commercial Payment revision');
        DB::table('commercial_payments')->where('id', $paymentRow->id)->update([
            'state' => CommercialPaymentAttemptState::ReversedRefunded->value,
            'revision' => $paymentRevision + 1,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'updated_at' => now(),
        ]);
        DB::table('commercial_payment_history')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'payment_id' => $paymentRow->id,
            'revision' => $paymentRevision + 1,
            'state' => CommercialPaymentAttemptState::ReversedRefunded->value,
            'actor_reference' => $actor->value,
            'reason' => $reason,
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'recorded_at' => now(),
        ]);
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value, string $label): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $validated = filter_var($value, FILTER_VALIDATE_INT);
            if ($validated !== false) {
                return $validated;
            }
        }

        throw new InvalidArgumentException($label.' is unavailable.');
    }
}
