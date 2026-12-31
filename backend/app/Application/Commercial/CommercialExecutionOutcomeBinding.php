<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Exact persisted refund, payout or chargeback instruction an adapter must authenticate. */
final readonly class CommercialExecutionOutcomeBinding
{
    /**
     * @param  list<array{obligation_reference:string,amount_minor:int,currency:string}>  $allocations
     */
    public function __construct(
        public string $executionType,
        public string $executionReference,
        public string $contextReference,
        public string $relatedReference,
        public string $methodReference,
        public int $amountMinor,
        public string $currency,
        public string $state,
        public int $revision,
        public array $allocations = [],
    ) {}

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'execution_type' => $this->executionType,
            'execution_reference' => $this->executionReference,
            'context_reference' => $this->contextReference,
            'related_reference' => $this->relatedReference,
            'method_reference' => $this->methodReference,
            'amount_minor' => $this->amountMinor,
            'currency' => $this->currency,
            'state' => $this->state,
            'revision' => $this->revision,
            'allocations' => $this->allocations,
        ];
    }
}
