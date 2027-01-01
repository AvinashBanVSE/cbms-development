<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/**
 * Derived premium-support applicability. This is not a Permission, Scope,
 * Clearance, Delegation or Approval and cannot grant access by itself.
 */
final readonly class CommercialSupportEntitlementDecision
{
    public function __construct(
        public bool $allowed,
        public CommercialEntitlementEligibility $eligibility,
    ) {
        if ($allowed && ($eligibility->entitlementReference !== 'support.premium'
            || $eligibility->state !== CommercialEntitlementEligibilityState::Effective
            || $eligibility->definition === null
            || $eligibility->definition->valueType !== 'boolean'
            || $eligibility->definition->composition !== CommercialEntitlementComposition::Boolean
            || $eligibility->configuredValue() !== true)) {
            throw new InvalidArgumentException('Premium support entitlement decision is unavailable.');
        }
    }
}
