<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier;
use App\Application\Commercial\CommercialSubscriptionProviderMigrationCutoverEvidenceVerifier;
use App\Application\Commercial\CommercialTrialConversionAcceptanceEvidenceVerifier;
use App\Application\Commercial\DatabaseCommercialTrialConversionAcceptanceEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialSubscriptionProviderMigrationCutoverEvidenceVerifier;
use Tests\TestCase;

final class CommercialSubscriptionProviderMigrationCompositionTest extends TestCase
{
    public function test_trial_conversion_uses_the_persisted_exact_acceptance_verifier(): void
    {
        self::assertInstanceOf(
            DatabaseCommercialTrialConversionAcceptanceEvidenceVerifier::class,
            app(CommercialTrialConversionAcceptanceEvidenceVerifier::class),
        );
    }

    public function test_application_composition_keeps_provider_migration_acceptance_fail_closed(): void
    {
        self::assertInstanceOf(
            FailClosedCommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier::class,
            app(CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier::class),
        );
    }

    public function test_application_composition_keeps_provider_migration_cutover_fail_closed(): void
    {
        self::assertInstanceOf(
            FailClosedCommercialSubscriptionProviderMigrationCutoverEvidenceVerifier::class,
            app(CommercialSubscriptionProviderMigrationCutoverEvidenceVerifier::class),
        );
    }
}
