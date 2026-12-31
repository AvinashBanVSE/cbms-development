<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\ExternalNotificationRecipientSelector;
use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationExternalRecipientEligibilityReader;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class ExternalNotificationRecipientSelectorTest extends TestCase
{
    public function test_registered_external_recipient_requires_verified_identity_and_destination_evidence(): void
    {
        $reference = 'external-contact:synthetic';
        $candidate = new NotificationRecipientCandidate(
            $reference, 'organization', 'org-1', 'verified-destination:synthetic',
        );
        $reader = new class($candidate) implements NotificationExternalRecipientEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function verifiedCandidate(string $externalRecipientReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                $this->received = [$externalRecipientReference, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return $this->candidate;
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request($reference);
        $registry->registerForCapability($request->capability, new ExternalNotificationRecipientSelector($reader, 'external_recipient'));

        $selection = $registry->resolve($request);

        self::assertSame([$candidate], $selection->recipients);
        self::assertSame([
            $reference, 'organization', 'org-1', 'support.communication', 'current_authorized', null,
        ], $reader->received);
    }

    public function test_unverified_external_recipient_is_rejected_without_fallback(): void
    {
        $reader = new class implements NotificationExternalRecipientEligibilityReader
        {
            public function verifiedCandidate(string $externalRecipientReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return null;
            }
        };

        $this->expectExceptionMessage('External notification recipient verification is unavailable.');
        (new ExternalNotificationRecipientSelector($reader, 'external_recipient'))
            ->resolve($this->request('external-contact:unverified'));
    }

    public function test_authoritative_reader_cannot_substitute_another_identity_or_context(): void
    {
        $reader = new class implements NotificationExternalRecipientEligibilityReader
        {
            public function verifiedCandidate(string $externalRecipientReference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return new NotificationRecipientCandidate(
                    'external-contact:other', $context, 'org-other', 'verified-destination:synthetic',
                );
            }
        };

        $this->expectExceptionMessage('External notification recipient verification is unavailable.');
        (new ExternalNotificationRecipientSelector($reader, 'external_recipient'))
            ->resolve($this->request('external-contact:requested'));
    }

    private function request(string $externalRecipient): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'support.external_contact', 'external', 'organization', 'support.communication',
            'verified external contact with eligible destination', 'minimum verified destination proof', 'current_authorized',
        );
        $event = new NotificationEventDefinitionContract(
            'support', 'support.external', ['organization'], [
                'external_recipient' => [
                    'type' => 'reference', 'classification' => 'sensitive', 'source' => 'support',
                    'allowed_purposes' => ['support.communication'], 'required' => true,
                ],
            ], [], ['support.external_contact'], [], ['support.notification'], ['support.communication'], 'sensitive', [
                'support.external_contact' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'support.communication',
            ['type' => 'organization', 'reference' => 'org-1'], ['external_recipient' => $externalRecipient],
        );
    }
}
