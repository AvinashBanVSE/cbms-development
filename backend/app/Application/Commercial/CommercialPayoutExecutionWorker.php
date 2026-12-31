<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/** Commits payout Processing before provider I/O and leaves uncertain outcomes for reconciliation. */
final readonly class CommercialPayoutExecutionWorker
{
    public function __construct(
        private CommercialPayoutStore $payouts,
        private CommercialPayoutProviderAdapter $provider,
    ) {}

    public function execute(
        CanonicalIdentifier $payout,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): ?int {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new InvalidArgumentException('Commercial payout provider work requires an independent commit.');
        }
        $binding = $this->payouts->executionBinding($payout);
        if ($binding->state !== CommercialPayoutState::Pending->value
            || $binding->revision !== $expectedRevision
            || $binding->methodReference !== $this->provider->methodReference()) {
            throw new InvalidArgumentException('Commercial payout provider binding is unavailable.');
        }

        $processingRevision = $this->payouts->process($payout, $expectedRevision, $actor, $reason);
        $processing = $this->payouts->executionBinding($payout);
        if ($processing->state !== CommercialPayoutState::Processing->value
            || $processing->revision !== $processingRevision
            || $processing->toArray() !== [...$binding->toArray(),
                'state' => CommercialPayoutState::Processing->value,
                'revision' => $processingRevision]) {
            throw new InvalidArgumentException('Commercial payout provider binding changed before execution.');
        }

        try {
            $evidence = $this->provider->submit($processing);
        } catch (Throwable) {
            // A transport failure may follow bank acceptance; keep the payout unresolved.
            return null;
        }
        if ($evidence === null) {
            return null;
        }

        return $this->payouts->recordOutcome($payout, $processingRevision, $evidence, $actor, $reason);
    }
}
