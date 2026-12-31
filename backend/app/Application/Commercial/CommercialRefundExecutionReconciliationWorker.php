<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Reconciles uncertain refunds by inquiry only; it never resubmits an external effect. */
final readonly class CommercialRefundExecutionReconciliationWorker
{
    public function __construct(
        private CommercialRefundExecutionStore $refunds,
        private CommercialRefundOutcomeInquiryAdapter $provider,
    ) {}

    public function reconcile(
        CanonicalIdentifier $refund,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): ?int {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new InvalidArgumentException('Commercial refund reconciliation requires an independent commit.');
        }
        $binding = $this->refunds->executionBinding($refund);
        if ($binding->state !== CommercialRefundExecutionState::Processing->value
            || $binding->revision !== $expectedRevision
            || $binding->methodReference !== $this->provider->methodReference()) {
            throw new InvalidArgumentException('Commercial refund reconciliation binding is unavailable.');
        }
        $this->refunds->authorizeOutcomeInquiry($refund, $expectedRevision, $actor, $reason);

        try {
            $evidence = $this->provider->inquire($binding);
        } catch (Throwable) {
            // A failed inquiry says nothing about whether the original request took effect.
            return null;
        }
        if ($evidence === null) {
            return null;
        }

        return $this->refunds->recordOutcome($refund, $expectedRevision, $evidence, $actor, $reason);
    }
}
