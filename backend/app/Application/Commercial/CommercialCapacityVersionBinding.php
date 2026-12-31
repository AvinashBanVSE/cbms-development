<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Exact versioned Capacity definition selected for one published Product. */
final readonly class CommercialCapacityVersionBinding
{
    public function __construct(
        public string $productReference,
        public int $productVersion,
        public string $capacityReference,
        public int $capacityVersion,
        public CommercialCapacityKind $kind,
        public string $reservationReference,
        public string $definitionFingerprint,
    ) {
        foreach ([$productReference, $capacityReference, $reservationReference] as $reference) {
            if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Commercial Capacity version binding is unavailable.');
            }
        }
        if ($productVersion < 1 || $capacityVersion < 1
            || preg_match('/^[a-f0-9]{64}$/D', $definitionFingerprint) !== 1) {
            throw new InvalidArgumentException('Commercial Capacity version binding is unavailable.');
        }
    }

    /** @return array{product_reference:string,product_version:int,capacity_reference:string,capacity_version:int,kind:string,reservation_reference:string,definition_fingerprint:string} */
    public function toArray(): array
    {
        return [
            'product_reference' => $this->productReference,
            'product_version' => $this->productVersion,
            'capacity_reference' => $this->capacityReference,
            'capacity_version' => $this->capacityVersion,
            'kind' => $this->kind->value,
            'reservation_reference' => $this->reservationReference,
            'definition_fingerprint' => $this->definitionFingerprint,
        ];
    }
}
