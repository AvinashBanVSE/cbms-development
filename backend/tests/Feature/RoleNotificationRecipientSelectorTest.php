<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRoleRecipientEligibilityReader;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\RoleNotificationRecipientSelector;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RoleNotificationRecipientSelectorTest extends TestCase
{
    public function test_registry_returns_exact_context_candidates_from_authoritative_role_resolution(): void
    {
        $role = '018f2b1a-9c10-7abc-8def-0123456789ab';
        $candidates = [
            new NotificationRecipientCandidate('018f2b1a-9c10-7abc-8def-0123456789ac', 'main', 'portal-1', 'member:synthetic-1'),
            new NotificationRecipientCandidate('018f2b1a-9c10-7abc-8def-0123456789ad', 'main', 'portal-1', 'member:synthetic-2'),
        ];
        $reader = new class($candidates) implements NotificationRoleRecipientEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly array $candidates) {}

            public function eligibleCandidates(string $roleReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                $this->received = [$roleReference, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return $this->candidates;
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request($role);
        $registry->registerForCapability($request->capability, new RoleNotificationRecipientSelector($reader, 'role'));

        $selection = $registry->resolve($request);

        self::assertSame($candidates, $selection->recipients);
        self::assertSame([$role, 'main', 'portal-1', 'account.security', 'current_authorized', null], $reader->received);
    }

    public function test_empty_authoritative_role_membership_returns_no_recipients(): void
    {
        $reader = new class implements NotificationRoleRecipientEligibilityReader
        {
            public function eligibleCandidates(string $roleReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                return [];
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request('018f2b1a-9c10-7abc-8def-0123456789ab');
        $registry->registerForCapability($request->capability, new RoleNotificationRecipientSelector($reader, 'role'));

        self::assertSame([], $registry->resolve($request)->recipients);
    }

    public function test_candidate_for_another_context_fails_closed(): void
    {
        $reader = new class implements NotificationRoleRecipientEligibilityReader
        {
            public function eligibleCandidates(string $roleReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                return [new NotificationRecipientCandidate(
                    '018f2b1a-9c10-7abc-8def-0123456789ac', 'organization', $contextReference, 'member:synthetic',
                )];
            }
        };
        $selector = new RoleNotificationRecipientSelector($reader, 'role');

        $this->expectExceptionMessage('Notification role eligibility is unavailable.');
        $selector->resolve($this->request('018f2b1a-9c10-7abc-8def-0123456789ab'));
    }

    public function test_missing_explicit_role_reference_never_reaches_the_authority_reader(): void
    {
        $reader = new class implements NotificationRoleRecipientEligibilityReader
        {
            public function eligibleCandidates(string $roleReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                throw new InvalidArgumentException('Missing role reached authority reader.');
            }
        };

        $this->expectExceptionMessage('Explicit notification role reference is unavailable.');
        (new RoleNotificationRecipientSelector($reader, 'role'))->resolve($this->request('missing', 'text'));
    }

    public function test_event_time_basis_is_passed_to_role_authority_reader(): void
    {
        $occurredAt = CarbonImmutable::parse('2027-01-01T12:00:00Z');
        $reader = new class implements NotificationRoleRecipientEligibilityReader
        {
            public ?CarbonImmutable $received = null;

            public function eligibleCandidates(string $roleReference, string $context, string $contextReference,
                string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                $this->received = $occurredAt;

                return [];
            }
        };

        (new RoleNotificationRecipientSelector($reader, 'role'))->resolve(
            $this->request('018f2b1a-9c10-7abc-8def-0123456789ab', 'uuid', 'event', $occurredAt),
        );

        self::assertSame($occurredAt, $reader->received);
    }

    private function request(
        string $role,
        string $fieldType = 'uuid',
        string $eventTimeBasis = 'current_authorized',
        ?CarbonImmutable $occurredAt = null,
    ): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'security.role', 'role', 'main', 'account.security', 'current eligible assignee',
            'safe current role projection', $eventTimeBasis,
        );
        $event = new NotificationEventDefinitionContract(
            'security', 'security.account', ['main'], [
                'role' => [
                    'type' => $fieldType, 'classification' => 'sensitive', 'source' => 'security',
                    'allowed_purposes' => ['account.security'], 'required' => true,
                ],
            ], [], ['security.role'], [], ['security.notification'], ['account.security'], 'sensitive', [
                'security.role' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'account.security', ['type' => 'main', 'reference' => 'portal-1'], ['role' => $role],
            occurredAt: $occurredAt,
        );
    }
}
