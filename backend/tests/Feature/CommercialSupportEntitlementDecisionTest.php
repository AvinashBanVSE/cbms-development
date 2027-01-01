<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialEntitlementComposition;
use App\Application\Commercial\CommercialEntitlementDefinition;
use App\Application\Commercial\CommercialEntitlementEligibility;
use App\Application\Commercial\CommercialEntitlementEligibilityState;
use App\Application\Commercial\CommercialSupportEntitlementDecision;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialSupportEntitlementDecisionTest extends TestCase
{
    public function test_allowed_decision_requires_effective_boolean_premium_support(): void
    {
        $decision = new CommercialSupportEntitlementDecision(true, $this->eligibility(
            'support.premium', CommercialEntitlementEligibilityState::Effective,
            new CommercialEntitlementDefinition('boolean', 'enabled', 'support', CommercialEntitlementComposition::Boolean, true),
        ));

        self::assertTrue($decision->allowed);
    }

    public function test_allowed_decision_rejects_non_premium_ineffective_or_non_boolean_terms(): void
    {
        $invalid = [
            $this->eligibility('support.basic', CommercialEntitlementEligibilityState::Effective,
                new CommercialEntitlementDefinition('boolean', 'enabled', 'support', CommercialEntitlementComposition::Boolean)),
            $this->eligibility('support.premium', CommercialEntitlementEligibilityState::Restricted,
                new CommercialEntitlementDefinition('boolean', 'enabled', 'support', CommercialEntitlementComposition::Boolean)),
            $this->eligibility('support.premium', CommercialEntitlementEligibilityState::Effective,
                new CommercialEntitlementDefinition('integer', 'count', 'support', CommercialEntitlementComposition::Maximum)),
            $this->eligibility('support.premium', CommercialEntitlementEligibilityState::Effective,
                new CommercialEntitlementDefinition('boolean', 'enabled', 'support', CommercialEntitlementComposition::Boolean, false)),
            $this->eligibility('support.premium', CommercialEntitlementEligibilityState::Effective,
                new CommercialEntitlementDefinition('boolean', 'enabled', 'support', CommercialEntitlementComposition::Boolean)),
        ];

        foreach ($invalid as $eligibility) {
            try {
                new CommercialSupportEntitlementDecision(true, $eligibility);
                self::fail('An unsupported premium support decision was allowed.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function eligibility(
        string $reference,
        CommercialEntitlementEligibilityState $state,
        CommercialEntitlementDefinition $definition,
    ): CommercialEntitlementEligibility {
        return new CommercialEntitlementEligibility(
            $reference,
            $state,
            $definition,
            CanonicalIdentifier::generate(),
            ['product:version:1'],
            'test entitlement decision',
        );
    }
}
