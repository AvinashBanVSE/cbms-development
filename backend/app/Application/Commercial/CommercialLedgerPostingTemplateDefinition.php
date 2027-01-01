<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use DateTimeImmutable;
use InvalidArgumentException;

/** A versioned, non-executable mapping for Payment Allocation ledger posting. */
final readonly class CommercialLedgerPostingTemplateDefinition
{
    public function __construct(
        public string $contextReference,
        public string $templateReference,
        public int $version,
        public string $debitLineReference,
        public string $debitAccountReference,
        public string $creditLineReference,
        public string $creditAccountReference,
        public DateTimeImmutable $effectiveFrom,
        public ?DateTimeImmutable $effectiveUntil = null,
    ) {
        foreach ([
            [$contextReference, 'Commercial ledger context'],
            [$templateReference, 'Commercial ledger posting template'],
            [$debitLineReference, 'Commercial ledger debit line'],
            [$debitAccountReference, 'Commercial ledger debit account'],
            [$creditLineReference, 'Commercial ledger credit line'],
            [$creditAccountReference, 'Commercial ledger credit account'],
        ] as [$value, $label]) {
            self::reference($value, $label);
        }
        if ($version < 1 || $debitLineReference === $creditLineReference
            || $debitAccountReference === $creditAccountReference
            || ($effectiveUntil !== null && $effectiveUntil <= $effectiveFrom)) {
            throw new InvalidArgumentException('Commercial ledger posting template is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'context_reference' => $this->contextReference,
            'template_reference' => $this->templateReference,
            'version' => $this->version,
            'source_event' => CommercialEventContracts::PAYMENT_ALLOCATED,
            'currency_code' => 'INR',
            'debit_line_reference' => $this->debitLineReference,
            'debit_account_reference' => $this->debitAccountReference,
            'credit_line_reference' => $this->creditLineReference,
            'credit_account_reference' => $this->creditAccountReference,
            'effective_from' => CommercialInstant::encode($this->effectiveFrom),
            'effective_until' => $this->effectiveUntil === null
                ? null : CommercialInstant::encode($this->effectiveUntil),
        ];
    }

    private static function reference(string $value, string $label): void
    {
        if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $value) !== 1) {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
    }
}
