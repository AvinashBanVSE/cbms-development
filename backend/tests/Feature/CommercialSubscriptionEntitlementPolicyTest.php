<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialGracePolicy;
use App\Application\Commercial\CommercialSubscriptionEntitlementPolicy;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CommercialSubscriptionEntitlementPolicyTest extends TestCase
{
    public function test_entitlement_subset_rejects_duplicate_references(): void
    {
        self::assertNull(CommercialSubscriptionEntitlementPolicy::references([
            'trial_entitlement_references' => ['feature.portal', 'feature.portal'],
        ], 'trial_entitlement_references'));
    }

    public function test_entitlement_subset_preserves_unique_ordered_references(): void
    {
        self::assertSame(['feature.portal', 'capacity.users'], CommercialSubscriptionEntitlementPolicy::references([
            'trial_entitlement_references' => ['feature.portal', 'capacity.users'],
        ], 'trial_entitlement_references'));
    }

    public function test_grace_policy_rejects_duplicate_accepted_entitlements(): void
    {
        self::assertNull(CommercialGracePolicy::fromAcceptedTerms([
            'grace_entitlement_references' => ['feature.portal', 'feature.portal'],
            'grace_effective_from' => '2030-01-01T00:00:00Z',
            'grace_effective_until' => '2030-01-08T00:00:00Z',
            'trial_grace_allowed' => false,
        ], new DateTimeImmutable('2030-01-01T00:00:00Z')));
    }
}
