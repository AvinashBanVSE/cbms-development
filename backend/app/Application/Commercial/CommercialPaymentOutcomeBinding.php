<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Exact persisted attempt context an evidence adapter must authenticate. */
final readonly class CommercialPaymentOutcomeBinding
{
    public function __construct(
        public string $attemptReference,
        public string $contextReference,
        public string $commercialAccountReference,
        public string $invoiceReference,
        public string $methodReference,
        public int $amountMinor,
        public string $currency,
        public CommercialPaymentAttemptState $state,
        public int $revision,
    ) {}

    /** @return array<string,int|string> */
    public function toArray(): array
    {
        return [
            'attempt_reference' => $this->attemptReference,
            'context_reference' => $this->contextReference,
            'commercial_account_reference' => $this->commercialAccountReference,
            'invoice_reference' => $this->invoiceReference,
            'method_reference' => $this->methodReference,
            'amount_minor' => $this->amountMinor,
            'currency' => $this->currency,
            'state' => $this->state->value,
            'revision' => $this->revision,
        ];
    }
}
