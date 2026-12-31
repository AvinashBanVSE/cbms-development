<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Reconciles an uncertain payment by inquiry only; it never resubmits collection. */
final readonly class CommercialPaymentExecutionReconciliationWorker
{
    public function __construct(
        private CommercialPaymentAttemptStore $attempts,
        private CommercialPaymentOutcomeInquiryAdapter $provider,
    ) {}

    public function reconcile(CanonicalIdentifier $attempt, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): ?int
    {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new InvalidArgumentException('Commercial payment reconciliation requires an independent commit.');
        }
        $binding = $this->attempts->executionBinding($attempt);
        if ($binding->state !== CommercialPaymentAttemptState::Processing
            || $binding->revision !== $expectedRevision
            || $binding->methodReference !== $this->provider->methodReference()) {
            throw new InvalidArgumentException('Commercial payment reconciliation binding is unavailable.');
        }
        $this->attempts->authorizeOutcomeInquiry($attempt, $expectedRevision, $actor, $reason);

        try {
            $evidence = $this->provider->inquire($binding);
        } catch (Throwable) {
            return null;
        }
        if ($evidence === null) {
            return null;
        }

        return $this->attempts->recordOutcome($attempt, $expectedRevision, $evidence, $actor, $reason);
    }
}
