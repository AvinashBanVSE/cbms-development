<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Domain\AccountIdentity\AccountState;
use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;

/** Applies the central entitlement resolver to the premium-support boundary. */
final readonly class CommercialSupportEntitlementResolver
{
    public function __construct(private CommercialEntitlementEligibilityResolver $eligibility = new CommercialEntitlementEligibilityResolver) {}

    public function resolve(
        CanonicalIdentifier $subscription,
        string $entitlementReference,
        ?CarbonImmutable $at = null,
    ): CommercialSupportEntitlementDecision {
        $eligibility = $this->eligibility->resolve($subscription, $entitlementReference, $at);

        return new CommercialSupportEntitlementDecision(
            $entitlementReference === 'support.premium'
                && $eligibility->definition?->valueType === 'boolean'
                && $eligibility->definition->composition === CommercialEntitlementComposition::Boolean
                && $eligibility->state === CommercialEntitlementEligibilityState::Effective,
            $eligibility,
        );
    }

    /**
     * SUP.R039–040. Narrow an independently authorized registered purpose for
     * the current user. A representative needs their own evaluated identity.
     * This commercial filter grants neither session access nor an SLA.
     *
     * @param list<CommercialSupportPurpose> $authorizedPurposes
     * @param list<CommercialSupportPurpose> $contractPurposes
     */
    public function basicApplicable(
        CommercialSubscriptionState $subscription,
        AccountState $account,
        BusinessState $entity,
        CommercialSupportPurpose $purpose,
        array $authorizedPurposes,
        array $contractPurposes,
        bool $qualifiedRestrictedRoute,
    ): bool {
        if (! in_array($purpose, $authorizedPurposes, true)
            || ($purpose !== CommercialSupportPurpose::Ordinary && ! $qualifiedRestrictedRoute)) {
            return false;
        }

        $restricted = $purpose !== CommercialSupportPurpose::Ordinary;
        $subscriber = match ($subscription) {
            CommercialSubscriptionState::Active => true,
            CommercialSubscriptionState::Trial, CommercialSubscriptionState::GracePeriod =>
                in_array($purpose, $contractPurposes, true),
            CommercialSubscriptionState::PendingActivation => in_array($purpose, [
                CommercialSupportPurpose::Intake, CommercialSupportPurpose::Activation,
                CommercialSupportPurpose::ContractSupport,
            ], true),
            CommercialSubscriptionState::Suspended => in_array($purpose, [
                CommercialSupportPurpose::Billing, CommercialSupportPurpose::Renewal,
                CommercialSupportPurpose::Security, CommercialSupportPurpose::Restoration,
            ], true),
            CommercialSubscriptionState::Expired => in_array($purpose, [
                CommercialSupportPurpose::Renewal, CommercialSupportPurpose::Billing,
                CommercialSupportPurpose::DataGovernance, CommercialSupportPurpose::Closure,
            ], true),
            CommercialSubscriptionState::Cancelled => in_array($purpose, [
                CommercialSupportPurpose::RemainingObligation, CommercialSupportPurpose::Complaint,
            ], true),
        };
        $business = match ($entity) {
            BusinessState::Active => true,
            BusinessState::Draft, BusinessState::PendingVerification, BusinessState::Deactivated => $restricted,
            BusinessState::Suspended => in_array($purpose, [
                CommercialSupportPurpose::Restoration, CommercialSupportPurpose::Complaint,
                CommercialSupportPurpose::Security,
            ], true),
            BusinessState::Closed => in_array($purpose, [
                CommercialSupportPurpose::Historical, CommercialSupportPurpose::Financial,
                CommercialSupportPurpose::DataGovernance,
            ], true),
        };
        $user = match ($account) {
            AccountState::Active => true,
            AccountState::Locked => $purpose === CommercialSupportPurpose::Recovery,
            AccountState::PendingVerification => in_array($purpose, [
                CommercialSupportPurpose::Setup, CommercialSupportPurpose::Verification,
                CommercialSupportPurpose::Intake,
            ], true),
            AccountState::Suspended, AccountState::Deactivated => $restricted,
            AccountState::Terminated => false,
        };

        return $subscriber && $business && $user;
    }
}
