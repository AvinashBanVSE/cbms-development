<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Identifies one immutable reconciliation of a settlement obligation. */
final readonly class CommercialSettlementReconciliationDefinition
{
    public function __construct(
        public string $contextReference,
        public string $obligationReference,
        public string $reconciliationReference,
    ) {
        foreach ([$contextReference, $obligationReference, $reconciliationReference] as $reference) {
            if ($reference === '' || trim($reference) !== $reference || mb_strlen($reference) > 150
                || preg_match('/[\r\n\x00]/', $reference) === 1
                || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Commercial settlement reconciliation reference is unavailable.');
            }
        }
    }
}
