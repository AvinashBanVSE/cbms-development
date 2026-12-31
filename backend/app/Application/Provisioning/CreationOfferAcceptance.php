<?php

declare(strict_types=1);

namespace App\Application\Provisioning;

use InvalidArgumentException;

/** Opaque references to commercial acceptance and activation evidence bound to one creation attempt. */
final readonly class CreationOfferAcceptance
{
    public function __construct(
        public string $acceptanceReference,
        public string $activationEvidence,
    ) {
        foreach ([$acceptanceReference, $activationEvidence] as $reference) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Initial commercial acceptance evidence is unavailable.');
            }
        }
    }

    /** @return array{acceptance_reference:string,activation_evidence:string} */
    public function binding(): array
    {
        return [
            'acceptance_reference' => $this->acceptanceReference,
            'activation_evidence' => $this->activationEvidence,
        ];
    }
}
