<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Commits refund Processing before provider I/O and leaves uncertain outcomes for reconciliation. */
final readonly class CommercialRefundExecutionWorker
{
    public function __construct(
        private CommercialRefundExecutionStore $refunds,
        private CommercialRefundProviderAdapter $provider,
    ) {}

    public function execute(
        CanonicalIdentifier $refund,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): ?int {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new InvalidArgumentException('Commercial refund provider work requires an independent commit.');
        }
        $binding = $this->refunds->executionBinding($refund);
        if ($binding->state !== CommercialRefundExecutionState::Pending->value
            || $binding->revision !== $expectedRevision
            || $binding->methodReference !== $this->provider->methodReference()) {
            throw new InvalidArgumentException('Commercial refund provider binding is unavailable.');
        }

        $processingRevision = $this->refunds->process($refund, $expectedRevision, $actor, $reason);
        $processing = $this->refunds->executionBinding($refund);
        if ($processing->state !== CommercialRefundExecutionState::Processing->value
            || $processing->revision !== $processingRevision
            || $processing->toArray() !== [...$binding->toArray(),
                'state' => CommercialRefundExecutionState::Processing->value,
                'revision' => $processingRevision]) {
            throw new InvalidArgumentException('Commercial refund provider binding changed before execution.');
        }

        try {
            $evidence = $this->provider->submit($processing);
        } catch (Throwable) {
            // A transport failure may follow provider acceptance; keep the refund unresolved.
            return null;
        }
        if ($evidence === null) {
            return null;
        }

        return $this->refunds->recordOutcome($refund, $processingRevision, $evidence, $actor, $reason);
    }
}
