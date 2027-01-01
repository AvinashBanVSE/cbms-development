<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Verifies completed structural migration and exact commercial continuity before atomic cutover. */
interface CommercialSubscriptionProviderMigrationCutoverEvidenceVerifier
{
    public function verify(CommercialSubscriptionProviderMigrationCutoverBinding $binding): void;
}
