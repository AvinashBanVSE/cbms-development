<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Exact persisted pending order a failure-evidence adapter must authenticate. */
final readonly class CommercialOrderFailureBinding
{
    public function __construct(
        public string $orderReference,
        public string $contextReference,
        public string $commercialAccountReference,
        public string $subjectReference,
        public string $operationReference,
        public string $termsFingerprint,
        public string $state,
        public int $revision,
        public ?string $effectiveAt,
        public ?string $expiresAt,
    ) {}

    /** @return array<string,int|string|null> */
    public function toArray(): array
    {
        return [
            'order_reference' => $this->orderReference,
            'context_reference' => $this->contextReference,
            'commercial_account_reference' => $this->commercialAccountReference,
            'subject_reference' => $this->subjectReference,
            'operation_reference' => $this->operationReference,
            'terms_fingerprint' => $this->termsFingerprint,
            'state' => $this->state,
            'revision' => $this->revision,
            'effective_at' => $this->effectiveAt,
            'expires_at' => $this->expiresAt,
        ];
    }
}
