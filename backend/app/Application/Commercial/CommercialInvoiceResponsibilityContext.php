<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Explicit invoice grouping identities; none is inferred from the Commercial Account. */
final readonly class CommercialInvoiceResponsibilityContext
{
    public function __construct(
        public string $sellerReference,
        public string $issuerReference,
        public string $billingPartyReference,
        public string $taxContextReference,
    ) {
        foreach ([
            [$sellerReference, 'Commercial invoice seller'],
            [$issuerReference, 'Commercial invoice issuer'],
            [$billingPartyReference, 'Commercial invoice billing party'],
            [$taxContextReference, 'Commercial invoice tax context'],
        ] as [$reference, $label]) {
            self::reference($reference, $label);
        }
    }

    /** @return array{seller_reference:string,issuer_reference:string,billing_party_reference:string,tax_context_reference:string} */
    public function toArray(): array
    {
        return [
            'seller_reference' => $this->sellerReference,
            'issuer_reference' => $this->issuerReference,
            'billing_party_reference' => $this->billingPartyReference,
            'tax_context_reference' => $this->taxContextReference,
        ];
    }

    private static function reference(string $value, string $label): void
    {
        if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
            || preg_match('/[\r\n\x00]/', $value) === 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $value) !== 1) {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
    }
}
