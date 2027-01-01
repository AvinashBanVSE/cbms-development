<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier;
use Tests\TestCase;

final class CommercialSubscriptionProviderMigrationCompositionTest extends TestCase
{
    public function test_application_composition_keeps_provider_migration_acceptance_fail_closed(): void
    {
        self::assertInstanceOf(
            FailClosedCommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier::class,
            app(CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier::class),
        );
    }
}
