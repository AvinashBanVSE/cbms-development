<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Reconciles uncertain payouts by inquiry only; it never resubmits a disbursement. */
final readonly class CommercialPayoutExecutionReconciliationWorker
{
    public function __construct(
        private CommercialPayoutStore $payouts,
        private CommercialPayoutOutcomeInquiryAdapter $provider,
    ) {}

    public function reconcile(CanonicalIdentifier $payout, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): ?int
    {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new InvalidArgumentException('Commercial payout reconciliation requires an independent commit.');
        }
        $binding = $this->payouts->executionBinding($payout);
        if ($binding->state !== CommercialPayoutState::Processing->value
            || $binding->revision !== $expectedRevision
            || $binding->methodReference !== $this->provider->methodReference()) {
            throw new InvalidArgumentException('Commercial payout reconciliation binding is unavailable.');
        }
        $this->payouts->authorizeOutcomeInquiry($payout, $expectedRevision, $actor, $reason);

        try {
            $evidence = $this->provider->inquire($binding);
        } catch (Throwable) {
            return null;
        }
        if ($evidence === null) {
            return null;
        }

        return $this->payouts->recordOutcome($payout, $expectedRevision, $evidence, $actor, $reason);
    }
}
