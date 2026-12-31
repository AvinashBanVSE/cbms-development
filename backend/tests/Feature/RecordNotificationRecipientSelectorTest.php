<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecordRecipientEligibilityEvidence;
use App\Application\Communication\NotificationRecordRecipientEligibilityReader;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use Carbon\CarbonImmutable;
use App\Application\Communication\RecordNotificationRecipientSelector;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RecordNotificationRecipientSelectorTest extends TestCase
{
    public function test_registry_resolves_candidates_from_exact_record_binding_evidence(): void
    {
        $record = 'support-ticket:01JRECORD';
        $occurredAt = CarbonImmutable::parse('2027-01-01T12:00:00Z');
        $candidate = new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ab', 'organization', 'org-1', 'participant:synthetic',
        );
        $reader = new class($candidate, $record) implements NotificationRecordRecipientEligibilityReader
        {
            public array $received = [];

            public function __construct(
                private readonly NotificationRecipientCandidate $candidate,
                private readonly string $record,
            ) {}

            public function eligibleForRecord(string $recordReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                $this->received = [$recordReference, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return [new NotificationRecordRecipientEligibilityEvidence(
                    $this->candidate, $this->record, $context, $contextReference, 'record-binding:synthetic',
                )];
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request($record, $occurredAt);
        $registry->registerForCapability($request->capability, new RecordNotificationRecipientSelector($reader));

        $selection = $registry->resolve($request);

        self::assertSame([$candidate], $selection->recipients);
        self::assertSame([$record, 'organization', 'org-1', 'support.communication', 'event', $occurredAt], $reader->received);
    }

    public function test_missing_record_reference_is_rejected_before_record_reader(): void
    {
        $reader = new class implements NotificationRecordRecipientEligibilityReader
        {
            public function eligibleForRecord(string $recordReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                throw new InvalidArgumentException('Missing record reached record reader.');
            }
        };

        $this->expectExceptionMessage('Notification record recipient context is unavailable.');
        (new RecordNotificationRecipientSelector($reader))->resolve($this->request(null));
    }

    public function test_reader_cannot_substitute_another_record_or_context(): void
    {
        $reader = new class implements NotificationRecordRecipientEligibilityReader
        {
            public function eligibleForRecord(string $recordReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                return [new NotificationRecordRecipientEligibilityEvidence(
                    new NotificationRecipientCandidate(
                        '018f2b1a-9c10-7abc-8def-0123456789ab', $context, $contextReference, 'participant:synthetic',
                    ), 'support-ticket:OTHER', $context, $contextReference, 'record-binding:synthetic',
                )];
            }
        };

        $this->expectExceptionMessage('Notification record recipient evidence is unavailable.');
        (new RecordNotificationRecipientSelector($reader))->resolve($this->request('support-ticket:01JRECORD'));
    }

    private function request(?string $record, ?CarbonImmutable $occurredAt = null): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'support.requester', 'record', 'organization', 'support.communication',
            'current authorized ticket participant', 'safe current support projection', 'event',
        );
        $event = new NotificationEventDefinitionContract(
            'support', 'support.ticket', ['organization'], [
                'event' => [
                    'type' => 'text', 'classification' => 'normal', 'source' => 'support',
                    'allowed_purposes' => ['support.communication'], 'required' => true,
                ],
            ], [], ['support.requester'], [], ['support.notification'], ['support.communication'], 'sensitive', [
                'support.requester' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'support.communication',
            ['type' => 'organization', 'reference' => 'org-1'], ['event' => 'ticket-update'],
            recordReference: $record,
            occurredAt: $occurredAt,
        );
    }
}
