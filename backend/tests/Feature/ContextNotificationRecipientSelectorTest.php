<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\ContextNotificationRecipientSelector;
use App\Application\Communication\DatabaseNotificationContextRecipientEligibilityReader;
use App\Application\Communication\NotificationContextRecipientEligibilityReader;
use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class ContextNotificationRecipientSelectorTest extends TestCase
{
    public function test_registry_resolves_only_exact_context_candidates(): void
    {
        $candidate = new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ab', 'organization', 'org-1', 'context:synthetic',
        );
        $reader = new class($candidate) implements NotificationContextRecipientEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function eligibleInExactContext(string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                $this->received = [$context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return [$this->candidate];
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request();
        $registry->registerForCapability($request->capability, new ContextNotificationRecipientSelector($reader));

        $selection = $registry->resolve($request);

        self::assertSame([$candidate], $selection->recipients);
        self::assertSame(['organization', 'org-1', 'support.communication', 'current_authorized', null], $reader->received);
    }

    public function test_candidate_from_a_sibling_context_is_rejected(): void
    {
        $reader = new class implements NotificationContextRecipientEligibilityReader
        {
            public function eligibleInExactContext(string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                return [new NotificationRecipientCandidate(
                    '018f2b1a-9c10-7abc-8def-0123456789ab', $context, 'org-sibling', 'context:synthetic',
                )];
            }
        };

        $this->expectExceptionMessage('Notification context eligibility is unavailable.');
        (new ContextNotificationRecipientSelector($reader))->resolve($this->request());
    }

    private function request(): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'support.context_participant', 'context', 'organization', 'support.communication',
            'currently eligible declared context participant', 'safe current support projection', 'current_authorized',
        );
        $event = new NotificationEventDefinitionContract(
            'support', 'support.ticket', ['organization'], [
                'event' => [
                    'type' => 'text', 'classification' => 'normal', 'source' => 'support',
                    'allowed_purposes' => ['support.communication'], 'required' => true,
                ],
            ], [], ['support.context_participant'], [], ['support.notification'], ['support.communication'], 'sensitive', [
                'support.context_participant' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'support.communication',
            ['type' => 'organization', 'reference' => 'org-1'], ['event' => 'ticket-update'],
        );
    }

    public function test_database_context_reader_rejects_unsupported_context_without_fallback(): void
    {
        $member = CanonicalIdentifier::generate();
        $portal = CanonicalIdentifier::generate();
        $candidate = new NotificationRecipientCandidate($member->value, 'main', $portal->value, 'account:synthetic');
        $accounts = new class($candidate) implements NotificationSpecificUserEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function eligibleCandidate(string $accountReference, string $context, string $contextReference,
                string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                $this->received[] = [$accountReference, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return $this->candidate;
            }
        };
        $reader = new DatabaseNotificationContextRecipientEligibilityReader($accounts);
        $result = $reader->eligibleInExactContext('unsupported', $portal->value, 'support.communication', 'event', null);

        self::assertSame([], $result);
        self::assertSame([], $accounts->received);
    }
}
