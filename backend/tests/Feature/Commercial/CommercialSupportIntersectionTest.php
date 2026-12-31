<?php

declare(strict_types=1);

namespace Tests\Feature\Commercial;

use App\Application\Commercial\CommercialSubscriptionState as Subscription;
use App\Application\Commercial\CommercialSupportEntitlementResolver;
use App\Application\Commercial\CommercialSupportPurpose as Purpose;
use App\Domain\AccountIdentity\AccountState;
use App\Domain\BusinessIdentity\BusinessState;
use PHPUnit\Framework\TestCase;

final class CommercialSupportIntersectionTest extends TestCase
{
    public function test_all_state_combinations_require_authority_and_ordinary_access_is_narrow(): void
    {
        $resolver = new CommercialSupportEntitlementResolver;
        foreach (Subscription::cases() as $subscription) {
            foreach (AccountState::cases() as $account) {
                foreach (BusinessState::cases() as $business) {
                    foreach (Purpose::cases() as $purpose) {
                        self::assertFalse($resolver->basicApplicable($subscription, $account, $business,
                            $purpose, [], [$purpose], true));
                    }
                    $ordinary = Purpose::Ordinary;
                    self::assertSame($account === AccountState::Active && $business === BusinessState::Active
                        && in_array($subscription, [Subscription::Active, Subscription::Trial, Subscription::GracePeriod], true),
                        $resolver->basicApplicable($subscription, $account, $business,
                            $ordinary, [$ordinary], [$ordinary], false));
                }
            }
        }
    }

    public function test_restricted_purposes_must_survive_every_boundary(): void
    {
        $resolver = new CommercialSupportEntitlementResolver;
        $check = static fn (Subscription $subscription, AccountState $account, BusinessState $business,
            Purpose $purpose, bool $qualified = true) => $resolver->basicApplicable(
                $subscription, $account, $business, $purpose, [$purpose], [], $qualified,
            );
        self::assertTrue($check(Subscription::Suspended, AccountState::Active, BusinessState::Suspended, Purpose::Security));
        self::assertFalse($check(Subscription::Suspended, AccountState::Active, BusinessState::Suspended, Purpose::Billing));
        self::assertFalse($check(Subscription::Suspended, AccountState::Active, BusinessState::Suspended, Purpose::Security, false));
        self::assertTrue($check(Subscription::Expired, AccountState::Active, BusinessState::Closed, Purpose::DataGovernance));
        self::assertFalse($check(Subscription::Cancelled, AccountState::Terminated, BusinessState::Active, Purpose::Complaint));
        self::assertTrue($check(Subscription::PendingActivation, AccountState::PendingVerification, BusinessState::Draft, Purpose::Intake));
        self::assertFalse($check(Subscription::Trial, AccountState::Active, BusinessState::Active, Purpose::Ordinary));
        self::assertFalse($check(Subscription::GracePeriod, AccountState::Active, BusinessState::Active, Purpose::Ordinary));
        self::assertTrue($check(Subscription::Active, AccountState::Locked, BusinessState::Active, Purpose::Recovery));
    }
}
