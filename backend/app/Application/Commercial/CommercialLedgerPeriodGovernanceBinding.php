<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Exact period and actor facts submitted to financial validation or reopening approval. */
final readonly class CommercialLedgerPeriodGovernanceBinding
{
    public function __construct(
        public string $operation,
        public CanonicalIdentifier $period,
        public string $contextReference,
        public string $periodReference,
        public string $currentState,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public CanonicalIdentifier $actor,
        public string $reason,
        /** Approval identity supplied for reopening; excluded from the frozen payload it verifies. */
        public ?CanonicalIdentifier $approvalRequest = null,
    ) {
        $expectedState = match ($operation) {
            'close' => 'open',
            'reopen' => 'closed',
            default => null,
        };
        if ($expectedState === null || $currentState !== $expectedState
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $contextReference) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $periodReference) !== 1
            || $endsAt <= $startsAt || ! mb_check_encoding($reason, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial financial period governance binding is unavailable.');
        }
    }

    public function evidenceKind(): string
    {
        return $this->operation === 'close' ? 'financial_validation' : 'configured_approval';
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'period_id' => $this->period->value,
            'context_reference' => $this->contextReference,
            'period_reference' => $this->periodReference,
            'current_state' => $this->currentState,
            'starts_at' => CommercialInstant::encode($this->startsAt),
            'ends_at' => CommercialInstant::encode($this->endsAt),
            'actor_reference' => $this->actor->value,
            'reason' => $this->reason,
            'evidence_kind' => $this->evidenceKind(),
        ];
    }
}
