<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Reconciles uncertain chargebacks by inquiry only; it never resubmits an external effect. */
final readonly class CommercialChargebackExecutionReconciliationWorker
{
    public function __construct(
        private CommercialChargebackExecutionStore $chargebacks,
        private CommercialChargebackOutcomeInquiryAdapter $provider,
    ) {}

    public function reconcile(CanonicalIdentifier $chargeback, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): ?int
    {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new InvalidArgumentException('Commercial chargeback reconciliation requires an independent commit.');
        }
        $binding = $this->chargebacks->executionBinding($chargeback);
        if ($binding->state !== CommercialChargebackExecutionState::Processing->value
            || $binding->revision !== $expectedRevision
            || $binding->methodReference !== $this->provider->methodReference()) {
            throw new InvalidArgumentException('Commercial chargeback reconciliation binding is unavailable.');
        }
        $this->chargebacks->authorizeOutcomeInquiry($chargeback, $expectedRevision, $actor, $reason);

        try {
            $evidence = $this->provider->inquire($binding);
        } catch (Throwable) {
            return null;
        }
        if ($evidence === null) {
            return null;
        }

        return $this->chargebacks->recordOutcome($chargeback, $expectedRevision, $evidence, $actor, $reason);
    }
}
