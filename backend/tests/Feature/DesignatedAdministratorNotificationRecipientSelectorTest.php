<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DesignatedAdministratorNotificationRecipientSelector;
use App\Application\Communication\NotificationDesignatedAdministratorEligibilityReader;
use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DesignatedAdministratorNotificationRecipientSelectorTest extends TestCase
{
    public function test_registered_selector_resolves_only_the_exact_context_designation(): void
    {
        $candidate = new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ab', 'organization', 'org-1', 'designation:synthetic',
        );
        $reader = new class($candidate) implements NotificationDesignatedAdministratorEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function designatedAdministrator(string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                $this->received = [$context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return $this->candidate;
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request();
        $registry->registerForCapability($request->capability, new DesignatedAdministratorNotificationRecipientSelector($reader));

        $selection = $registry->resolve($request);

        self::assertSame([$candidate], $selection->recipients);
        self::assertSame(['organization', 'org-1', 'support.communication', 'current_authorized', null], $reader->received);
    }

    public function test_missing_designation_is_rejected_without_owner_or_admin_fallback(): void
    {
        $reader = new class implements NotificationDesignatedAdministratorEligibilityReader
        {
            public function designatedAdministrator(string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return null;
            }
        };

        $this->expectExceptionMessage('Designated notification administrator is unavailable.');
        (new DesignatedAdministratorNotificationRecipientSelector($reader))->resolve($this->request());
    }

    public function test_designation_for_another_entity_is_rejected(): void
    {
        $reader = new class implements NotificationDesignatedAdministratorEligibilityReader
        {
            public function designatedAdministrator(string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return new NotificationRecipientCandidate(
                    '018f2b1a-9c10-7abc-8def-0123456789ac', $context, 'org-2', 'designation:synthetic',
                );
            }
        };

        $this->expectExceptionMessage('Designated notification administrator is unavailable.');
        (new DesignatedAdministratorNotificationRecipientSelector($reader))->resolve($this->request());
    }

    public function test_occurrence_time_is_forwarded_to_designation_authority_reader(): void
    {
        $occurredAt = CarbonImmutable::parse('2027-01-01T12:00:00Z');
        $candidate = new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ab', 'organization', 'org-1', 'designation:synthetic',
        );
        $reader = new class($candidate) implements NotificationDesignatedAdministratorEligibilityReader
        {
            public ?CarbonImmutable $received = null;

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function designatedAdministrator(string $context, string $contextReference, string $purpose,
                string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                $this->received = $occurredAt;

                return $this->candidate;
            }
        };

        (new DesignatedAdministratorNotificationRecipientSelector($reader))->resolve(
            $this->request('event', $occurredAt),
        );

        self::assertSame($occurredAt, $reader->received);
    }

    private function request(string $eventTimeBasis = 'current_authorized', ?CarbonImmutable $occurredAt = null): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'support.admin', 'designated_administrator', 'organization', 'support.communication',
            'current designated eligible administrator', 'safe current support projection', $eventTimeBasis,
        );
        $event = new NotificationEventDefinitionContract(
            'support', 'support.ticket', ['organization'], [
                'trigger' => [
                    'type' => 'text', 'classification' => 'normal', 'source' => 'support',
                    'allowed_purposes' => ['support.communication'], 'required' => true,
                ],
            ], [], ['support.admin'], [], ['support.notification'], ['support.communication'], 'sensitive', [
                'support.admin' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'support.communication',
            ['type' => 'organization', 'reference' => 'org-1'], ['trigger' => 'ticket-change'],
            occurredAt: $occurredAt,
        );
    }
}
