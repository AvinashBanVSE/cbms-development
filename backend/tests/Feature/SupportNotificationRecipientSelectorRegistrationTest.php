<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationRecordRecipientEligibilityEvidence;
use App\Application\Communication\NotificationRecordRecipientEligibilityReader;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Support\SupportNotificationEventCatalog;
use App\Application\Support\SupportNotificationRecipientSelectorRegistration;
use InvalidArgumentException;
use Tests\TestCase;

final class SupportNotificationRecipientSelectorRegistrationTest extends TestCase
{
    public function test_support_catalogue_capability_resolves_through_its_registered_record_selector(): void
    {
        $ticket = '018f2b1a-9c10-7abc-8def-0123456789ab';
        $reader = new class implements NotificationRecordRecipientEligibilityReader
        {
            public function eligibleForRecord(
                string $recordReference,
                string $context,
                string $contextReference,
                string $purpose,
                string $eventTimeBasis,
                ?\Carbon\CarbonImmutable $occurredAt,
            ): array {
                return [new NotificationRecordRecipientEligibilityEvidence(
                    new NotificationRecipientCandidate('synthetic-account', $context, $contextReference, 'synthetic-evidence'),
                    $recordReference, $context, $contextReference, 'synthetic-record-binding',
                )];
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $registration = new SupportNotificationRecipientSelectorRegistration($registry, $reader);
        $registration->register();
        $registration->register();
        $event = SupportNotificationEventCatalog::definitions()['support.ticket.submitted']['contract'];
        $capability = NotificationRecipientCapabilityContract::fromArray(
            'support.requester', $event->recipientCapabilityInventory['support.requester'],
        );
        $request = new NotificationRecipientSelectionRequest(
            $event,
            $capability,
            'support.communication',
            ['type' => 'support.ticket', 'reference' => $ticket],
            [
                'ticket_reference' => 'TKT-300',
                'state' => 'submitted',
                'support_scope_reference' => 'provider-300',
            ],
            recordReference: $ticket,
        );

        $selection = $registry->resolve($request);

        self::assertSame('synthetic-account', $selection->recipients[0]->reference);
        self::assertSame($ticket, $selection->contextReference);
    }

    public function test_registered_support_selector_rejects_evidence_for_another_record(): void
    {
        $ticket = '018f2b1a-9c10-7abc-8def-0123456789ab';
        $reader = new class implements NotificationRecordRecipientEligibilityReader
        {
            public function eligibleForRecord(
                string $recordReference,
                string $context,
                string $contextReference,
                string $purpose,
                string $eventTimeBasis,
                ?\Carbon\CarbonImmutable $occurredAt,
            ): array {
                return [new NotificationRecordRecipientEligibilityEvidence(
                    new NotificationRecipientCandidate('synthetic-account', $context, $contextReference, 'synthetic-evidence'),
                    'another-ticket', $context, $contextReference, 'synthetic-wrong-record-binding',
                )];
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        (new SupportNotificationRecipientSelectorRegistration($registry, $reader))->register();
        $event = SupportNotificationEventCatalog::definitions()['support.ticket.submitted']['contract'];
        $capability = NotificationRecipientCapabilityContract::fromArray(
            'support.requester', $event->recipientCapabilityInventory['support.requester'],
        );
        $request = new NotificationRecipientSelectionRequest(
            $event,
            $capability,
            'support.communication',
            ['type' => 'support.ticket', 'reference' => $ticket],
            [
                'ticket_reference' => 'TKT-301',
                'state' => 'submitted',
                'support_scope_reference' => 'provider-301',
            ],
            recordReference: $ticket,
        );

        $this->expectException(InvalidArgumentException::class);
        $registry->resolve($request);
    }
}
