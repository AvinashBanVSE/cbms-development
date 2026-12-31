<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Application\Communication\SpecificUserNotificationRecipientSelector;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SpecificUserNotificationRecipientSelectorTest extends TestCase
{
    public function test_selects_only_the_explicit_exact_account_after_authoritative_eligibility_resolution(): void
    {
        $account = '018f2b1a-9c10-7abc-8def-0123456789ab';
        $occurredAt = CarbonImmutable::parse('2026-01-02T03:04:05Z');
        $candidate = new NotificationRecipientCandidate($account, 'main', 'portal-1', 'eligibility:synthetic');
        $reader = new class($candidate) implements NotificationSpecificUserEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function eligibleCandidate(string $accountReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                $this->received = [$accountReference, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return $this->candidate;
            }
        };
        $selector = new SpecificUserNotificationRecipientSelector($reader, 'account');
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request($account, $occurredAt);
        $registry->registerForCapability($request->capability, $selector);

        $resolved = $registry->resolve($request);

        self::assertSame('specific_user', $selector->family());
        self::assertSame([$candidate], $resolved->recipients);
        self::assertSame([$account, 'main', 'portal-1', 'account.security', 'current_authorized', $occurredAt], $reader->received);
    }

    public function test_missing_authoritative_eligibility_does_not_select_an_account(): void
    {
        $reader = new class implements NotificationSpecificUserEligibilityReader
        {
            public function eligibleCandidate(string $accountReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return null;
            }
        };

        $this->expectExceptionMessage('Notification account eligibility is unavailable.');
        (new SpecificUserNotificationRecipientSelector($reader, 'account'))
            ->resolve($this->request('018f2b1a-9c10-7abc-8def-0123456789ab'));
    }

    public function test_authority_cannot_substitute_another_account_or_context(): void
    {
        $other = new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ac', 'main', 'portal-1', 'eligibility:synthetic',
        );
        $reader = new class($other) implements NotificationSpecificUserEligibilityReader
        {
            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function eligibleCandidate(string $accountReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return $this->candidate;
            }
        };

        $this->expectExceptionMessage('Notification account eligibility is unavailable.');
        (new SpecificUserNotificationRecipientSelector($reader, 'account'))
            ->resolve($this->request('018f2b1a-9c10-7abc-8def-0123456789ab'));
    }

    public function test_invalid_explicit_account_reference_is_rejected_before_authority_lookup(): void
    {
        $reader = new class implements NotificationSpecificUserEligibilityReader
        {
            public function eligibleCandidate(string $accountReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                throw new InvalidArgumentException('Invalid account reference reached eligibility authority.');
            }
        };

        $this->expectExceptionMessage('Explicit notification account reference is unavailable.');
        (new SpecificUserNotificationRecipientSelector($reader, 'account'))->resolve($this->request('not-an-account'));
    }

    private function request(string $account, ?CarbonImmutable $occurredAt = null): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'security.account_owner', 'specific_user', 'main', 'account.security',
            'current verified account holder', 'safe current security projection', 'current_authorized',
        );
        $event = new NotificationEventDefinitionContract(
            'security', 'security.credential', ['main'], [
                'account' => [
                    'type' => 'uuid', 'classification' => 'sensitive', 'source' => 'security',
                    'allowed_purposes' => ['account.security'], 'required' => true,
                ],
            ], [], ['security.account_owner'], [], ['security.notification'], ['account.security'], 'sensitive', [
                'security.account_owner' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'account.security', ['type' => 'main', 'reference' => 'portal-1'], ['account' => $account],
            occurredAt: $occurredAt,
        );
    }
}
