<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Verifies authoritative payment or another explicitly approved activation condition. */
interface CommercialSubscriptionActivationEvidenceVerifier
{
    public function verify(CommercialSubscriptionActivationBinding $binding): void;
}
