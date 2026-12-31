<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Application\Security\SecurityEventContracts;
use App\Application\Security\SecurityNotificationEventCatalog;
use App\Application\Security\SecurityNotificationRecipientSelectorRegistration;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

final class SecurityNotificationRecipientSelectorRegistrationTest extends TestCase
{
    public function test_security_account_owner_capability_resolves_from_its_registered_specific_user_selector(): void
    {
        $account = '018f2b1a-9c10-7abc-8def-0123456789ab';
        $session = '018f2b1a-9c10-7abc-8def-0123456789ac';
        $context = ['type' => 'security.session', 'reference' => $session];
        $reader = new class($account) implements NotificationSpecificUserEligibilityReader
        {
            public function __construct(private readonly string $account) {}

            public function eligibleCandidate(
                string $accountReference,
                string $context,
                string $contextReference,
                string $purpose,
                string $eventTimeBasis,
                ?CarbonImmutable $occurredAt,
            ): ?NotificationRecipientCandidate {
                if ($accountReference !== $this->account || $purpose !== 'account.security') {
                    return null;
                }

                return new NotificationRecipientCandidate(
                    $accountReference, $context, $contextReference, 'synthetic-security-eligibility',
                );
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $registration = new SecurityNotificationRecipientSelectorRegistration($registry, $reader);
        $registration->register();
        $registration->register();
        $event = SecurityNotificationEventCatalog::definitions()[SecurityEventContracts::SESSION_REVOKED]['contract'];
        $capability = NotificationRecipientCapabilityContract::fromArray(
            'security.account_owner', $event->recipientCapabilityInventory['security.account_owner'],
        );
        $request = new NotificationRecipientSelectionRequest(
            $event,
            $capability,
            'account.security',
            $context,
            ['account' => $account, 'session' => $session, 'operation' => 'sessions.revoke_other'],
        );

        $selection = $registry->resolve($request);

        self::assertCount(1, $selection->recipients);
        self::assertSame($account, $selection->recipients[0]->reference);
        self::assertSame($session, $selection->contextReference);
    }

    public function test_security_selector_rejects_a_candidate_for_another_account(): void
    {
        $account = '018f2b1a-9c10-7abc-8def-0123456789ab';
        $session = '018f2b1a-9c10-7abc-8def-0123456789ac';
        $reader = new class implements NotificationSpecificUserEligibilityReader
        {
            public function eligibleCandidate(
                string $accountReference,
                string $context,
                string $contextReference,
                string $purpose,
                string $eventTimeBasis,
                ?CarbonImmutable $occurredAt,
            ): ?NotificationRecipientCandidate {
                return new NotificationRecipientCandidate(
                    '018f2b1a-9c10-7abc-8def-0123456789ad', $context, $contextReference,
                    'synthetic-wrong-account-evidence',
                );
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        (new SecurityNotificationRecipientSelectorRegistration($registry, $reader))->register();
        $event = SecurityNotificationEventCatalog::definitions()[SecurityEventContracts::SESSION_REVOKED]['contract'];
        $capability = NotificationRecipientCapabilityContract::fromArray(
            'security.account_owner', $event->recipientCapabilityInventory['security.account_owner'],
        );
        $request = new NotificationRecipientSelectionRequest(
            $event,
            $capability,
            'account.security',
            ['type' => 'security.session', 'reference' => $session],
            ['account' => $account, 'session' => $session, 'operation' => 'sessions.revoke_other'],
        );

        $this->expectException(InvalidArgumentException::class);
        $registry->resolve($request);
    }
}
