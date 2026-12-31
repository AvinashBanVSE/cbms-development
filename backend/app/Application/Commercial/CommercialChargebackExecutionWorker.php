<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Commits chargeback Processing before provider I/O and leaves uncertain outcomes for reconciliation. */
final readonly class CommercialChargebackExecutionWorker
{
    public function __construct(
        private CommercialChargebackExecutionStore $chargebacks,
        private CommercialChargebackProviderAdapter $provider,
    ) {}

    public function execute(
        CanonicalIdentifier $chargeback,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): ?int {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new InvalidArgumentException('Commercial chargeback provider work requires an independent commit.');
        }
        $binding = $this->chargebacks->executionBinding($chargeback);
        if ($binding->state !== CommercialChargebackExecutionState::Pending->value
            || $binding->revision !== $expectedRevision
            || $binding->methodReference !== $this->provider->methodReference()) {
            throw new InvalidArgumentException('Commercial chargeback provider binding is unavailable.');
        }

        $processingRevision = $this->chargebacks->process($chargeback, $expectedRevision, $actor, $reason);
        $processing = $this->chargebacks->executionBinding($chargeback);
        if ($processing->state !== CommercialChargebackExecutionState::Processing->value
            || $processing->revision !== $processingRevision
            || $processing->toArray() !== [...$binding->toArray(),
                'state' => CommercialChargebackExecutionState::Processing->value,
                'revision' => $processingRevision]) {
            throw new InvalidArgumentException('Commercial chargeback provider binding changed before execution.');
        }

        try {
            $evidence = $this->provider->submit($processing);
        } catch (Throwable) {
            // A transport failure may follow provider acceptance; keep the chargeback unresolved.
            return null;
        }
        if ($evidence === null) {
            return null;
        }

        return $this->chargebacks->recordOutcome($chargeback, $processingRevision, $evidence, $actor, $reason);
    }
}
