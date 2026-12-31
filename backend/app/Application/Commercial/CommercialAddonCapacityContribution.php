<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** A published Add-on's typed, version-pinned capacity contribution. */
final readonly class CommercialAddonCapacityContribution
{
    public function __construct(
        public string $capacityReference,
        public int $capacityVersion,
        public string $measurementUnit,
        public CommercialEntitlementComposition $composition,
        public int $perUnitContribution,
    ) {
        foreach ([$capacityReference, $measurementUnit] as $identifier) {
            if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $identifier) !== 1) {
                throw new InvalidArgumentException('Commercial Add-on capacity contribution is unavailable.');
            }
        }
        if ($capacityVersion < 1 || $perUnitContribution < 0
            || ! in_array($composition, [CommercialEntitlementComposition::Additive,
                CommercialEntitlementComposition::Maximum, CommercialEntitlementComposition::Exclusive,
                CommercialEntitlementComposition::Replacement], true)) {
            throw new InvalidArgumentException('Commercial Add-on capacity contribution is unavailable.');
        }
    }

    /** @param array<array-key,mixed> $value */
    public static function fromArray(array $value): self
    {
        $keys = ['capacity_reference', 'capacity_version', 'measurement_unit', 'composition', 'per_unit_contribution'];
        if (array_is_list($value) || array_diff(array_keys($value), $keys) !== []
            || array_diff($keys, array_keys($value)) !== [] || ! is_string($value['capacity_reference'] ?? null)
            || ! is_int($value['capacity_version'] ?? null) || ! is_string($value['measurement_unit'] ?? null)
            || ! is_string($value['composition'] ?? null) || ! is_int($value['per_unit_contribution'] ?? null)) {
            throw new InvalidArgumentException('Commercial Add-on capacity contribution is unavailable.');
        }

        return new self($value['capacity_reference'], $value['capacity_version'], $value['measurement_unit'],
            CommercialEntitlementComposition::tryFrom($value['composition'])
                ?? throw new InvalidArgumentException('Commercial Add-on capacity composition is unavailable.'),
            $value['per_unit_contribution']);
    }

    /** @return array{capacity_reference:string,capacity_version:int,measurement_unit:string,composition:string,per_unit_contribution:int} */
    public function toArray(): array
    {
        return [
            'capacity_reference' => $this->capacityReference,
            'capacity_version' => $this->capacityVersion,
            'measurement_unit' => $this->measurementUnit,
            'composition' => $this->composition->value,
            'per_unit_contribution' => $this->perUnitContribution,
        ];
    }
}
