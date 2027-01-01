<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Verifies persisted acceptance of exact target terms before scheduling migration continuity. */
interface CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier
{
    public function verify(CommercialSubscriptionProviderMigrationAcceptanceBinding $binding): void;
}
