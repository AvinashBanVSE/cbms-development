<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Commits Processing before provider I/O and leaves uncertain outcomes for reconciliation. */
final readonly class CommercialPaymentExecutionWorker
{
    public function __construct(
        private CommercialPaymentAttemptStore $attempts,
        private CommercialPaymentExecutionAdmission $admission,
        private CommercialPaymentProviderAdapter $provider,
    ) {}

    public function execute(
        CanonicalIdentifier $attempt,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): ?int {
        if (DB::transactionLevel() !== 0 && ! app()->runningUnitTests()) {
            throw new \InvalidArgumentException('Commercial payment provider work requires an independent commit.');
        }
        $binding = $this->attempts->executionBinding($attempt);
        $methodReference = $this->provider->methodReference();
        if ($binding->state !== CommercialPaymentAttemptState::Initiated
            || $binding->revision !== $expectedRevision
            || $binding->methodReference !== $methodReference) {
            throw new \InvalidArgumentException('Commercial payment provider binding is unavailable.');
        }
        $this->admission->assertEligible($binding);

        $processingRevision = $this->attempts->markProcessing($attempt, $expectedRevision, $actor, $reason);
        $processing = $this->attempts->executionBinding($attempt);
        if ($processing->state !== CommercialPaymentAttemptState::Processing
            || $processing->revision !== $processingRevision
            || $processing->toArray() !== [...$binding->toArray(),
                'state' => CommercialPaymentAttemptState::Processing->value,
                'revision' => $processingRevision]) {
            throw new \InvalidArgumentException('Commercial payment provider binding changed before execution.');
        }

        try {
            $evidence = $this->provider->submit($processing);
        } catch (Throwable) {
            // A transport failure may occur after provider acceptance; it is unknown, not failed.
            return null;
        }
        if ($evidence === null) {
            return null;
        }

        return $this->attempts->recordOutcome($attempt, $processingRevision, $evidence, $actor, $reason);
    }
}
