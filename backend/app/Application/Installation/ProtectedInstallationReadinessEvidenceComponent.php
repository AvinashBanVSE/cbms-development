<?php

declare(strict_types=1);

namespace App\Application\Installation;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** One non-secret readiness result bound to an exact staged installation and expiry. */
final readonly class ProtectedInstallationReadinessEvidenceComponent
{
    public function __construct(
        public InstallationReadinessEvidenceState $state,
        public string $reference,
        public CanonicalIdentifier $target,
        public string $secretId,
        public int $generation,
        public string $inputFingerprint,
        public CarbonImmutable $validUntil,
        public ?string $purpose = null,
    ) {
        if ($reference === '' || $reference !== trim($reference) || strlen($reference) > 255
            || ! mb_check_encoding($reference, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1
            || trim($secretId) === '' || strlen($secretId) > 150
            || ! mb_check_encoding($secretId, 'UTF-8')
            || preg_match('/[\x00-\x1F\x7F]/', $secretId) === 1
            || $generation < 1 || preg_match('/^[a-f0-9]{64}$/D', $inputFingerprint) !== 1
            || ($purpose !== null && preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1)) {
            throw new InvalidArgumentException('Protected installation readiness component is unavailable.');
        }
    }

    public function matches(InstallationStagingPlan $plan, InstallationStagingReconciliation $reconciliation): bool
    {
        return $this->target->value === $plan->target->value
            && $this->target->value === $reconciliation->target->value
            && $this->secretId === $plan->secretId
            && $this->secretId === $reconciliation->secretId
            && $this->generation === $plan->generation
            && $this->generation === $reconciliation->generation
            && $this->inputFingerprint === $plan->inputFingerprint
            && $this->inputFingerprint === $reconciliation->inputFingerprint;
    }
}
