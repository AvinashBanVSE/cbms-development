<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelector;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NotificationRecipientSelectorRegistryTest extends TestCase
{
    public function test_registered_selector_returns_sorted_deduplicated_exact_context_recipients(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request();
        $registry->registerForCapability($request->capability, new class implements NotificationRecipientSelector
        {
            public function family(): string
            {
                return 'specific_user';
            }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                return [
                    new NotificationRecipientCandidate('user:02', 'main', 'portal-1', 'eligibility:02'),
                    new NotificationRecipientCandidate('user:01', 'main', 'portal-1', 'eligibility:01'),
                    new NotificationRecipientCandidate('user:02', 'main', 'portal-1', 'eligibility:02'),
                ];
            }
        });

        $selection = $registry->resolve($request);

        self::assertSame(['user:01', 'user:02'], array_map(
            static fn (NotificationRecipientCandidate $recipient): string => $recipient->reference,
            $selection->recipients,
        ));
        self::assertSame('account.security', $selection->purpose);
        self::assertSame('portal-1', $selection->contextReference);
    }

    public function test_numeric_recipient_references_use_the_selection_byte_order(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request();
        $registry->registerForCapability($request->capability, new class implements NotificationRecipientSelector
        {
            public function family(): string
            {
                return 'specific_user';
            }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                return [
                    new NotificationRecipientCandidate('2', 'main', 'portal-1', 'eligibility:2'),
                    new NotificationRecipientCandidate('10', 'main', 'portal-1', 'eligibility:10'),
                ];
            }
        });

        $selection = $registry->resolve($request);

        self::assertSame(['10', '2'], array_map(
            static fn (NotificationRecipientCandidate $recipient): string => $recipient->reference,
            $selection->recipients,
        ));
    }

    public function test_missing_selector_fails_closed_without_creating_a_recipient(): void
    {
        $this->expectExceptionMessage('Notification recipient selector is unavailable.');

        (new NotificationRecipientSelectorRegistry)->resolve($this->request());
    }

    public function test_exact_capability_bindings_dispatch_different_selectors_within_one_family(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $requests = [];
        foreach (['security.actor' => 'actor-account', 'security.subject' => 'subject-account'] as $code => $account) {
            $request = $this->capabilityRequest($code, 'actor_subject');
            $requests[$code] = $request;
            $registry->registerForCapability($request->capability, new class($account) implements NotificationRecipientSelector
            {
                public function __construct(private readonly string $account) {}

                public function family(): string
                {
                    return 'actor_subject';
                }

                public function resolve(NotificationRecipientSelectionRequest $request): array
                {
                    return [new NotificationRecipientCandidate(
                        $this->account, $request->capability->context, $request->context['reference'],
                        'eligibility:'.$request->capability->code,
                    )];
                }
            });
        }

        $actorSelection = $registry->resolve($requests['security.actor']);
        $subjectSelection = $registry->resolve($requests['security.subject']);

        self::assertSame('actor-account', $actorSelection->recipients[0]->reference);
        self::assertSame('subject-account', $subjectSelection->recipients[0]->reference);
    }

    public function test_capability_bindings_are_isolated_by_the_complete_contract(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $requests = [];
        foreach ([
            'account facts' => 'account-recipient',
            'delegated account facts' => 'delegate-recipient',
        ] as $dataAccess => $recipient) {
            $capability = new NotificationRecipientCapabilityContract(
                'security.account', 'actor_subject', 'main', 'account.security',
                'eligible event identity', $dataAccess,
            );
            $event = new NotificationEventDefinitionContract(
                'security', 'security.session', ['main'], [], [], ['security.account'], [],
                ['security.notification'], ['account.security'], 'sensitive',
                ['security.account' => $capability->toArray()],
            );
            $request = new NotificationRecipientSelectionRequest(
                $event, $capability, 'account.security', ['type' => 'main', 'reference' => 'portal-1'], [],
            );
            $requests[$dataAccess] = $request;
            $registry->registerForCapability($capability, new class($recipient) implements NotificationRecipientSelector
            {
                public function __construct(private readonly string $recipient) {}

                public function family(): string { return 'actor_subject'; }

                public function resolve(NotificationRecipientSelectionRequest $request): array
                {
                    return [new NotificationRecipientCandidate(
                        $this->recipient, $request->capability->context,
                        $request->context['reference'], 'eligibility:'.$this->recipient,
                    )];
                }
            });
        }

        self::assertSame('account-recipient', $registry->resolve($requests['account facts'])->recipients[0]->reference);
        self::assertSame('delegate-recipient', $registry->resolve($requests['delegated account facts'])->recipients[0]->reference);
    }

    public function test_unregistered_capability_does_not_inherit_another_capability_binding(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $actor = $this->capabilityRequest('security.actor', 'actor_subject');
        $registry->registerForCapability($actor->capability, new class implements NotificationRecipientSelector
        {
            public function family(): string { return 'actor_subject'; }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                return [];
            }
        });

        $this->expectExceptionMessage('Notification recipient selector is unavailable.');
        $registry->resolve($this->capabilityRequest('security.subject', 'actor_subject'));
    }

    public function test_capability_registration_rejects_a_selector_from_another_family(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->capabilityRequest('security.actor', 'actor_subject');
        $selector = new class implements NotificationRecipientSelector
        {
            public function family(): string { return 'record'; }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                return [];
            }
        };

        $this->expectExceptionMessage('Notification recipient selector capability is unavailable.');
        $registry->registerForCapability($request->capability, $selector);
    }

    public function test_selector_output_for_another_context_is_rejected(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request();
        $registry->registerForCapability($request->capability, new class implements NotificationRecipientSelector
        {
            public function family(): string
            {
                return 'specific_user';
            }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                return [new NotificationRecipientCandidate('user:01', 'organization', 'portal-1', 'eligibility:01')];
            }
        });

        $this->expectExceptionMessage('Notification recipient candidate context is unavailable.');

        $registry->resolve($request);
    }

    public function test_selector_output_for_another_exact_context_is_rejected(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request();
        $registry->registerForCapability($request->capability, new class implements NotificationRecipientSelector
        {
            public function family(): string
            {
                return 'specific_user';
            }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                return [new NotificationRecipientCandidate('user:01', 'main', 'portal-2', 'eligibility:01')];
            }
        });

        $this->expectExceptionMessage('Notification recipient candidate context is unavailable.');

        $registry->resolve($request);
    }

    public function test_selector_output_with_conflicting_duplicate_evidence_is_rejected(): void
    {
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request();
        $registry->registerForCapability($request->capability, new class implements NotificationRecipientSelector
        {
            public function family(): string
            {
                return 'specific_user';
            }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                return [
                    new NotificationRecipientCandidate('user:01', 'main', 'portal-1', 'eligibility:first'),
                    new NotificationRecipientCandidate('user:01', 'main', 'portal-1', 'eligibility:conflict'),
                ];
            }
        });

        $this->expectExceptionMessage('Notification recipient candidate evidence is ambiguous.');

        $registry->resolve($request);
    }

    public function test_policy_capability_must_match_the_exact_event_inventory(): void
    {
        $event = new NotificationEventDefinitionContract(
            'security', 'security.account', ['main'], [], [], ['security.owner'], [],
            ['security-notification'], ['account.security'], 'sensitive', [
                'security.owner' => [
                    'selector_family' => 'specific_user', 'context' => 'main',
                    'purpose' => 'account.security', 'eligibility' => 'current_authorization',
                    'data_access' => 'owner_contact', 'event_time_basis' => 'current_authorized',
                ],
            ],
        );
        $capability = new NotificationRecipientCapabilityContract(
            'security.owner', 'role', 'main', 'account.security',
            'current_authorization', 'owner_contact', 'current_authorized',
        );

        $this->expectExceptionMessage('Notification recipient selection capability is unavailable.');

        new NotificationRecipientSelectionRequest(
            $event, $capability, 'account.security',
            ['type' => 'main', 'reference' => 'portal-1'], [],
        );
    }

    public function test_occurrence_identity_rejects_all_ascii_control_bytes(): void
    {
        $base = $this->request();

        foreach (["actor:\x01synthetic", "actor:\x7Fsynthetic"] as $actorReference) {
            try {
                new NotificationRecipientSelectionRequest(
                    $base->event, $base->capability, $base->purpose, $base->context, $base->payload,
                    actorReference: $actorReference,
                );
                self::fail('A control character was accepted in notification occurrence identity.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification occurrence identity is unavailable.', $exception->getMessage());
            }
        }
    }

    private function request(): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'security.owner', 'specific_user', 'main', 'account.security',
            'current_authorization', 'owner_contact', 'current_authorized',
        );
        $event = new NotificationEventDefinitionContract(
            'security', 'security.account', ['main'], [], [], ['security.owner'], [],
            ['security-notification'], ['account.security'], 'sensitive', [
                'security.owner' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'account.security',
            ['type' => 'main', 'reference' => 'portal-1'], [],
        );
    }

    private function capabilityRequest(string $code, string $family): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            $code, $family, 'main', 'account.security', 'eligible event identity', 'authorized account facts',
        );
        $event = new NotificationEventDefinitionContract(
            'security', 'security.session', ['main'], [], [], [$code], [],
            ['security.notification'], ['account.security'], 'sensitive', [$code => $capability->toArray()],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'account.security', ['type' => 'main', 'reference' => 'portal-1'], [],
            actorReference: 'actor:synthetic', subjectReference: 'subject:synthetic',
        );
    }
}
