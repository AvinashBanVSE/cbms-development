<?php

declare(strict_types=1);

namespace App\Application\Installation;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Provider evidence outcome bound to one exact staged setup delivery. */
final readonly class InstallationOwnerDeliveryReconciliation
{
    public function __construct(
        public InstallationOwnerDeliveryReconciliationOutcome $outcome,
        public string $evidenceReference,
        public CanonicalIdentifier $target,
        public int $generation,
        public string $inputFingerprint,
        public CanonicalIdentifier $setup,
        public string $purpose,
        public string $deliveryReference,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $evidenceReference) !== 1
            || $generation < 1 || preg_match('/^[a-f0-9]{64}$/D', $inputFingerprint) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            throw new InvalidArgumentException('Owner delivery reconciliation evidence unavailable.');
        }
        InstallationOwnerDeliveryReference::fromString($deliveryReference);
    }

    public function matches(
        InstallationStagingPlan $plan,
        string $setup,
        string $purpose,
        string $deliveryReference,
    ): bool {
        return $this->target->value === $plan->target->value
            && $this->generation === $plan->generation
            && hash_equals($this->inputFingerprint, $plan->inputFingerprint)
            && $this->setup->value === $setup
            && $this->purpose === $purpose
            && $this->deliveryReference === $deliveryReference;
    }
}
