<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\ActorSubjectNotificationRecipientSelector;
use App\Application\Communication\DatabaseNotificationActorSubjectEligibilityReader;
use App\Application\Communication\NotificationActorSubjectEligibilityReader;
use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ActorSubjectNotificationRecipientSelectorTest extends TestCase
{
    public function test_persisted_actor_is_resolved_through_exact_context_authority(): void
    {
        $candidate = new NotificationRecipientCandidate(
            'actor:synthetic', 'main', 'portal-1', 'actor-eligibility:synthetic',
        );
        $reader = new class($candidate) implements NotificationActorSubjectEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function eligibleCandidate(string $referenceKind, string $reference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                $this->received = [$referenceKind, $reference, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return $this->candidate;
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request(actor: 'actor:synthetic');
        $registry->registerForCapability($request->capability, new ActorSubjectNotificationRecipientSelector($reader, 'actor'));

        $selection = $registry->resolve($request);

        self::assertSame([$candidate], $selection->recipients);
        self::assertSame(['actor', 'actor:synthetic', 'main', 'portal-1', 'account.security', 'current_authorized', null], $reader->received);
    }

    public function test_system_actor_without_authoritative_human_recipient_is_rejected(): void
    {
        $reader = new class implements NotificationActorSubjectEligibilityReader
        {
            public function eligibleCandidate(string $referenceKind, string $reference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return null;
            }
        };

        $this->expectExceptionMessage('Notification occurrence recipient eligibility is unavailable.');
        (new ActorSubjectNotificationRecipientSelector($reader, 'actor'))
            ->resolve($this->request(actor: 'system:notification-worker'));
    }

    public function test_missing_subject_reference_is_rejected_without_fallback_to_actor(): void
    {
        $reader = new class implements NotificationActorSubjectEligibilityReader
        {
            public function eligibleCandidate(string $referenceKind, string $reference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                throw new InvalidArgumentException('Absent subject reached eligibility authority.');
            }
        };

        $this->expectExceptionMessage('Notification occurrence identity is unavailable.');
        (new ActorSubjectNotificationRecipientSelector($reader, 'subject'))
            ->resolve($this->request(actor: 'actor:synthetic'));
    }

    public function test_candidate_from_another_context_is_rejected(): void
    {
        $reader = new class implements NotificationActorSubjectEligibilityReader
        {
            public function eligibleCandidate(string $referenceKind, string $reference, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return new NotificationRecipientCandidate(
                    '018f2b1a-9c10-7abc-8def-0123456789ab', 'organization', $contextReference, 'actor:synthetic',
                );
            }
        };

        $this->expectExceptionMessage('Notification occurrence recipient eligibility is unavailable.');
        (new ActorSubjectNotificationRecipientSelector($reader, 'actor'))
            ->resolve($this->request(actor: 'actor:synthetic'));
    }

    public function test_candidate_for_another_account_in_the_same_context_is_rejected(): void
    {
        $reader = new class implements NotificationActorSubjectEligibilityReader
        {
            public function eligibleCandidate(string $referenceKind, string $reference, string $context,
                string $contextReference, string $purpose, string $eventTimeBasis,
                ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return new NotificationRecipientCandidate(
                    'different-account', $context, $contextReference, 'actor:synthetic',
                );
            }
        };

        $this->expectExceptionMessage('Notification occurrence recipient eligibility is unavailable.');
        (new ActorSubjectNotificationRecipientSelector($reader, 'actor'))
            ->resolve($this->request(actor: 'actor:synthetic'));
    }

    public function test_database_adapter_delegates_only_actor_or_subject_to_account_authority(): void
    {
        $occurredAt = CarbonImmutable::parse('2027-01-01T12:00:00Z');
        $candidate = new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ab', 'main', 'portal-1', 'account:synthetic',
        );
        $accounts = new class($candidate) implements NotificationSpecificUserEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function eligibleCandidate(string $accountReference, string $context, string $contextReference,
                string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                $this->received = [$accountReference, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return $this->candidate;
            }
        };
        $reader = new DatabaseNotificationActorSubjectEligibilityReader($accounts);

        self::assertSame($candidate, $reader->eligibleCandidate(
            'subject', $candidate->reference, 'main', 'portal-1', 'account.security', 'event', $occurredAt,
        ));
        self::assertSame([
            $candidate->reference, 'main', 'portal-1', 'account.security', 'event', $occurredAt,
        ], $accounts->received);
        self::assertNull($reader->eligibleCandidate(
            'system', $candidate->reference, 'main', 'portal-1', 'account.security', 'event', $occurredAt,
        ));
    }

    private function request(?string $actor = null, ?string $subject = null): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'security.actor_subject', 'actor_subject', 'main', 'account.security', 'eligible event actor or subject',
            'safe current security projection', 'current_authorized',
        );
        $event = new NotificationEventDefinitionContract(
            'security', 'security.session', ['main'], [
                'event' => [
                    'type' => 'text', 'classification' => 'normal', 'source' => 'security',
                    'allowed_purposes' => ['account.security'], 'required' => true,
                ],
            ], [], ['security.actor_subject'], [], ['security.notification'], ['account.security'], 'sensitive', [
                'security.actor_subject' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'account.security', ['type' => 'main', 'reference' => 'portal-1'], ['event' => 'occurred'],
            $actor, $subject,
        );
    }
}
